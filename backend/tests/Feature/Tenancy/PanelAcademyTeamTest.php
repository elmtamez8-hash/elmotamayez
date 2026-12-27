<?php

declare(strict_types=1);

use App\Filament\Resources\WorkspaceResource\Pages\ViewWorkspace;
use App\Filament\Resources\WorkspaceResource\RelationManagers\MembersRelationManager;
use App\Models\User;
use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Tenancy\Mail\TeamInvitationMail;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| The super admin runs an academy's team from the panel, by the site's own rules.
| Their own context is ANOTHER academy, so nothing may land there.
*/
beforeEach(function (): void {
    [$this->home] = $this->createWorkspaceWithOwner();
    [$this->academy, $this->owner] = $this->createWorkspaceWithOwner(['name' => 'Academy']);

    app(WorkspaceContext::class)->forWorkspace($this->academy, function (): void {
        [$this->teacher, $this->course] = $this->addTeacher($this->academy);
        $this->assistant = $this->addWorkspaceMember($this->academy, Roles::ASSISTANT_TEACHER);
        $this->appointAssistant($this->assistant, $this->teacher);
    });

    $this->admin = User::factory()->create(['is_super_admin' => true]);
    $this->actingAs($this->admin);
    app()->forgetInstance(WorkspaceContext::class);
    $this->setCurrentWorkspace($this->home, $this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->page = fn () => Livewire::test(ViewWorkspace::class, ['record' => $this->academy->getRouteKey()]);
    $this->team = fn () => Livewire::test(MembersRelationManager::class, ['ownerRecord' => $this->academy, 'pageClass' => ViewWorkspace::class]);
    $this->roleOf = fn (User $user): ?string => DB::table('workspace_members')
        ->where('workspace_id', $this->academy->getKey())->where('user_id', $user->getKey())->value('role');
    $this->linkedTo = fn (User $user): ?int => AssistantAssignment::query()->withoutWorkspaceScope()
        ->where('assistant_user_id', $user->getKey())->whereNull('revoked_at')->value('teacher_user_id');
});

it('invites a teacher with a link that lets them in, and only once they accept', function (): void {
    Mail::fake();
    $new = User::factory()->create(['email' => 'new.teacher@example.test']);

    $page = ($this->page)()
        ->callAction('inviteMember', ['email' => $new->email, 'role' => Roles::TEACHER])
        ->assertHasNoActionErrors()
        ->assertActionMounted('invitationLink');

    $link = $page->instance()->mountedActions[0]['arguments']['link'];
    Mail::assertSent(TeamInvitationMail::class, fn (TeamInvitationMail $mail): bool => $mail->hasTo($new->email) && $mail->link === $link);
    expect($page->instance()->mountedActions[0]['arguments']['sent'])->toBeTrue()
        ->and($link)->toStartWith(config('cms.site_url').'/invitations/')
        ->and(($this->roleOf)($new))->toBeNull()
        ->and((int) Invitation::query()->withoutWorkspaceScope()->sole()->workspace_id)->toBe((int) $this->academy->getKey());

    Sanctum::actingAs($new);
    $this->postJson('/api/v1/workspaces/invitations/'.basename($link).'/accept')->assertOk();
    expect(($this->roleOf)($new))->toBe(Roles::TEACHER);
});

it('still shows the link when the mail server refuses, and says it was not sent', function (): void {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp'));

    ($this->page)()
        ->callAction('inviteMember', ['email' => 'z@example.test', 'role' => Roles::TEACHER])
        ->assertActionMounted('invitationLink')
        ->assertMountedActionModalSee('تعذّر إرسال البريد');
});

it('escapes the academy name in the mail', function (): void {
    $html = (new TeamInvitationMail('<a href="https://evil.test">x</a>', 'مدرّس', 'https://site.test/invitations/t'))->render();

    expect($html)->not->toContain('<a href="https://evil.test"')->toContain('href="https://site.test/invitations/t"');
});

it('says why an invitation is refused, and writes none', function (): void {
    ($this->page)()
        ->callAction('inviteMember', ['email' => $this->teacher->email, 'role' => Roles::TEACHER])
        ->assertNotified('هذا الشخص ضمن فريقك بالفعل. غيّر دوره من قائمة الفريق.');

    // An assistant needs a teacher to work for.
    ($this->page)()
        ->callAction('inviteMember', ['email' => 'x@example.test', 'role' => Roles::ASSISTANT_TEACHER, 'teacher' => null])
        ->assertHasActionErrors(['teacher' => 'required']);

    expect(Invitation::query()->withoutWorkspaceScope()->count())->toBe(0);
});

it('moves a teacher to assistant with the teacher they will work for', function (): void {
    ($this->team)()
        ->callAction(TestAction::make('changeRole')->table($this->teacher), ['role' => Roles::ASSISTANT_TEACHER, 'teacher' => (string) $this->owner->uuid])
        ->assertHasNoActionErrors();

    expect(($this->roleOf)($this->teacher))->toBe(Roles::ASSISTANT_TEACHER)
        ->and(($this->linkedTo)($this->teacher))->toBe((int) $this->owner->getKey())
        ->and($this->course->refresh()->teacher_user_id)->toBeNull();
});

it('gives an assistant another teacher without touching the role', function (): void {
    ($this->team)()
        ->callAction(TestAction::make('changeRole')->table($this->assistant), ['role' => Roles::ASSISTANT_TEACHER, 'teacher' => (string) $this->owner->uuid])
        ->assertHasNoActionErrors();

    expect(($this->roleOf)($this->assistant))->toBe(Roles::ASSISTANT_TEACHER)
        ->and(($this->linkedTo)($this->assistant))->toBe((int) $this->owner->getKey());
});

it('makes an assistant a teacher and ends their assignment', function (): void {
    ($this->team)()
        ->callAction(TestAction::make('changeRole')->table($this->assistant), ['role' => Roles::TEACHER])
        ->assertHasNoActionErrors();

    expect(($this->roleOf)($this->assistant))->toBe(Roles::TEACHER)
        ->and(AssistantAssignment::query()->withoutWorkspaceScope()->whereNull('revoked_at')->count())->toBe(0);
});

it('offers no role change on the owner, and refuses an officer whose second factor is overdue', function (): void {
    ($this->team)()->assertActionHidden(TestAction::make('changeRole')->table($this->owner));

    $this->admin->securitySettings()->updateOrCreate([], ['two_factor_required_at' => now()->subDay()]);
    $this->actingAs($this->admin->fresh());

    ($this->team)()->callAction(TestAction::make('changeRole')->table($this->assistant), ['role' => Roles::TEACHER]);
    ($this->page)()->callAction('inviteMember', ['email' => 'y@example.test', 'role' => Roles::TEACHER]);

    expect(($this->roleOf)($this->assistant))->toBe(Roles::ASSISTANT_TEACHER)
        ->and(Invitation::query()->withoutWorkspaceScope()->count())->toBe(0);
});
