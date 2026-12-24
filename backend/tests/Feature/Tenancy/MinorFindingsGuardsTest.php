<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Models\Question;
use App\Modules\Assessments\Support\PracticePool;
use App\Modules\CMS\Models\Article;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Identity\Actions\AcceptRelation;
use App\Modules\Identity\Actions\LinkGuardian;
use App\Modules\Identity\Data\LinkGuardianData;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Identity\Support\RelationStatus;
use App\Modules\Identity\Support\RelationType;
use App\Modules\Identity\Support\TwoFactorCodes;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Support\NotificationsPersonalData;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Payments\Actions\SetPlanPrice;
use App\Modules\Payments\Models\Plan;
use App\Modules\Payments\Support\CallbackPayloadSanitizer;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Support\Roles;
use App\Modules\Tenancy\Support\TenancyPersonalData;
use App\Modules\Whiteboard\Support\SceneValidator;
use App\Modules\Whiteboard\Support\WhiteboardRefusal;
use App\Shared\Data\DataSubject;
use App\Shared\Support\GuardianPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

/** @return list<array<string, mixed>> the export comes in pages, one category at a time */
function exportedRows(iterable $export): array
{
    $rows = [];

    foreach ($export as $page) {
        array_push($rows, ...$page);
    }

    return $rows;
}

it('practises from no lesson that is a draft', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $student = $this->addWorkspaceMember($workspace, Roles::STUDENT);
    $lesson = Lesson::factory()->create(['workspace_id' => $workspace->id, 'status' => 'published']);
    $lesson->section?->update(['status' => 'published']);
    $lesson->chapter?->update(['status' => 'published']);
    Enrollment::factory()->create(['workspace_id' => $workspace->id, 'course_id' => $lesson->course_id, 'student_user_id' => $student->id, 'status' => 'active']);
    Question::factory()->create(['workspace_id' => $workspace->id, 'lesson_id' => $lesson->id, 'type' => 'mcq', 'is_active' => true]);

    $count = fn (): int => app(PracticePool::class)->questionsFor((int) $workspace->id, $student)->count();

    expect($count())->toBe(1);
    $lesson->update(['status' => 'draft']);
    expect($count())->toBe(0);
});

it('accepts a code from a fast phone once', function (): void {
    $google = app(Google2FA::class);
    $secret = $google->generateSecretKey();
    $ahead = $google->oathTotp($secret, $google->getTimestamp() + 1);
    $codes = app(TwoFactorCodes::class);

    expect($codes->verify($secret, $ahead))->toBeTrue()
        ->and($codes->verify($secret, $ahead))->toBeFalse();
});

it('lets no officer price the plans of a workspace they teach in', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $plan = Plan::factory()->create(['workspace_id' => $workspace->id]);
    Gate::before(fn (User $user) => $user->is($owner) ? true : null);

    expect(fn () => app(SetPlanPrice::class)->handle($owner, $plan, 100, $plan->pricedTerms()))
        ->toThrow(AuthorizationException::class);
});

it('shows a guardian no notice that guardians are never sent', function (): void {
    $child = User::factory()->create();

    foreach ([NotificationType::GuardianLinkRequested, NotificationType::ExamResult] as $type) {
        Notification::factory()->create(['recipient_user_id' => $child->id, 'type' => $type->value]);
    }

    $types = fn (?array $scope): array => collect(exportedRows(app(NotificationsPersonalData::class)->export(new DataSubject($child, grantedScope: $scope))))
        ->pluck('type')->filter()->unique()->sort()->values()->all();

    expect($types(null))->toContain(NotificationType::GuardianLinkRequested->value)
        ->and($types([GuardianPermission::Results]))->not->toContain(NotificationType::GuardianLinkRequested->value);
});

it('hands an invitation only to somebody who proved the address', function (): void {
    [$workspace] = $this->createWorkspaceWithOwner();
    $person = User::factory()->unverified()->create();
    Invitation::query()->create(['workspace_id' => $workspace->id, 'email' => $person->email, 'role' => 'student', 'token' => Str::random(40), 'expires_at' => now()->addWeek()]);
    $emails = fn (): array => collect(exportedRows(app(TenancyPersonalData::class)->export(new DataSubject($person->fresh()))))->pluck('email')->filter()->all();

    expect($emails())->toBe([]);
    $person->markEmailAsVerified();
    expect($emails())->toBe([$person->email]);
});

it('does not let an unanswered request keep the real parent out, and accepts one parent only', function (): void {
    $student = User::factory()->create(['platform_role' => PlatformRole::Student]);
    [$stranger, $parent] = User::factory()->count(2)->create(['platform_role' => PlatformRole::Parent])->all();
    $ask = fn (User $by): ParentStudentRelation => app(LinkGuardian::class)->handle($by, new LinkGuardianData(
        '', null, null, $student->uuid, RelationType::Parent, [GuardianPermission::Results],
    ));

    $first = $ask($stranger);
    $second = $ask($parent);
    app(AcceptRelation::class)->handle($student, $second);

    expect($second->fresh()->status)->toBe(RelationStatus::Active->value)
        ->and(fn () => app(AcceptRelation::class)->handle($student, $first))->toThrow(DomainException::class);
});

it('takes a suspended teacher off the public blog', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $workspace->forceFill(['participates_in_marketplace' => true])->save();
    $profile = TeacherProfile::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $owner->id, 'approval_status' => TeacherProfile::STATUS_APPROVED]);
    Article::factory()->create(['workspace_id' => $workspace->id, 'author_id' => $owner->id, 'status' => 'published', 'published_at' => now()->subDay()]);

    expect(Article::query()->publiclyListed()->count())->toBe(1);
    $profile->forceFill(['approval_status' => TeacherProfile::STATUS_SUSPENDED])->save();
    expect(Article::query()->publiclyListed()->count())->toBe(0);
});

it('keeps the workspace settings off the member payload', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    Sanctum::actingAs($owner);
    $this->setCurrentWorkspace($workspace, $owner);

    expect($this->getJson('/api/v1/workspaces')->assertOk()->getContent())->not->toContain('"settings"');
});

it('redacts a card number however it is written', function (): void {
    $clean = CallbackPayloadSanitizer::scrub(['a' => 4111111111111111, 'b' => 'paid with 4111 1111 1111 1111 today', 'c' => 1766600000]);

    expect(json_encode($clean))->not->toContain('4111')->and($clean['c'])->toBe(1766600000);
});

it('refuses a shared shape no browser could draw', function (): void {
    $shape = fn (mixed $height): array => [['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => $height]];

    app(SceneValidator::class)->validateLibraryElements($shape(500));
    expect(fn () => app(SceneValidator::class)->validateLibraryElements($shape(1_000_000_000)))->toThrow(WhiteboardRefusal::class);
});
