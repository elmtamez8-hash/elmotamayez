<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Identity\Support\TwoFactorChallenges;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Marketplace\Support\TeacherSlug;
use App\Modules\Notifications\Actions\SavePushSubscription;
use App\Modules\Notifications\Models\PushSubscription;
use App\Modules\Tenancy\Support\Roles;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;

it('prints a name in an admin notice as text, once, however often the notice is rebuilt', function (): void {
    $notice = Notification::make()->title('<a href="https://x.test">أحمد</a> & «ب»');
    $again = Notification::fromArray($notice->toArray());

    expect($notice->getTitle())->toBe('&lt;a href=&quot;https://x.test&quot;&gt;أحمد&lt;/a&gt; &amp; «ب»')
        ->and($again->getTitle())->toBe($notice->getTitle());
});

it('refuses to hide a person, so no message sharing their id disappears', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    Sanctum::actingAs($owner);
    $this->setCurrentWorkspace($workspace, $owner);

    $this->postJson('/api/v1/moderation/actions', [
        'subject_type' => 'user', 'subject_uuid' => $student->uuid, 'verdict' => 'hidden', 'reason' => 'سبب كافٍ للتجربة',
    ])->assertStatus(422);

    $this->assertDatabaseCount('moderation_actions', 0);
});

it('leaves a course the platform hid to the platform', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    Sanctum::actingAs($owner);
    $this->setCurrentWorkspace($workspace, $owner);
    $course = Course::factory()->create(['workspace_id' => $workspace->id, 'visibility' => 'hidden']);

    $this->putJson("/api/v1/courses/{$course->uuid}", ['visibility' => 'public'])->assertForbidden();
    expect($course->fresh()->visibility)->toBe('hidden');
});

it('ends a pending second step and a mailed reset link when the password changes', function (): void {
    $user = User::factory()->create(['password' => 'Old-Password-1!']);
    $challenge = TwoFactorChallenges::issue($user);
    $link = Password::broker()->createToken($user);

    expect(TwoFactorChallenges::user($challenge)?->is($user))->toBeTrue();

    Sanctum::actingAs($user);
    $this->postJson('/api/v1/auth/change-password', [
        'current_password' => 'Old-Password-1!', 'password' => 'New-Password-2!', 'password_confirmation' => 'New-Password-2!',
    ])->assertOk();

    expect(Hash::check('New-Password-2!', $user->fresh()->password))->toBeTrue()
        ->and(TwoFactorChallenges::user($challenge))->toBeNull()
        ->and(Password::broker()->tokenExists($user->fresh(), $link))->toBeFalse();
});

it('gives a teacher whose name is a uuid an address no other teacher answers to', function (): void {
    $uuid = '41c0f7a2-0f9e-4a53-9a55-0d6f0c1d2e3f';

    expect(TeacherSlug::for($uuid))->toBe('teacher-'.$uuid);
});

it('reinstates only a suspended teacher', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $teacher = TeacherProfile::factory()->create(['workspace_id' => $workspace->id, 'approval_status' => TeacherProfile::STATUS_REJECTED]);
    Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

    $this->postJson("/api/v1/admin/teachers/{$teacher->uuid}/reinstate")->assertStatus(422);
    expect($teacher->fresh()->approval_status)->toBe(TeacherProfile::STATUS_REJECTED);
});

it('stops notifying a browser whose sign-in was ended', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('phone')->accessToken;
    app(SavePushSubscription::class)->handle($user, 'https://push.test/a', 'k', 'a', 'phone', (int) $token->id);
    app(SavePushSubscription::class)->handle($user, 'https://push.test/b', 'k', 'a', 'old row');

    $heard = fn (): array => PushSubscription::query()->hearing($user)->orderBy('endpoint')->pluck('endpoint')->all();

    expect($heard())->toBe(['https://push.test/a', 'https://push.test/b']);
    $token->delete();
    expect($heard())->toBe(['https://push.test/b']);
});
