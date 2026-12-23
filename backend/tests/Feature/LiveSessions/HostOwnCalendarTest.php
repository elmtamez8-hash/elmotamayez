<?php

declare(strict_types=1);

use App\Modules\Community\Models\AssistantAssignment;
use App\Modules\Community\Models\AssistantScope;
use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Actions\CloseClassSession;
use App\Modules\LiveSessions\Actions\OpenBroadcastRoom;
use App\Modules\LiveSessions\Actions\RecordPresencePing;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\Tenancy\Support\Permissions;
use App\Modules\Tenancy\Support\Roles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeBroadcastProvider;

/*
| ⛔ A COLLEAGUE TEACHER NEVER RUNS ANOTHER TEACHER'S ROOM (owner decision
| 2026-12-21). `sessions.host` sits on the teacher role, so in the local journey
| run a second teacher opened and taught a private hour; delivery reads the
| calendar teacher's own attendance, so the hour counted as undelivered and the
| student was never charged. The calendar's teacher, the owner and an assistant
| still host — the same rule that answers that teacher's private requests.
*/

beforeEach(function (): void {
    Queue::fake();
    $this->app->instance(BroadcastProviderInterface::class, new FakeBroadcastProvider);

    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->getKey());

    $this->teacher = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);
    $this->colleague = $this->addWorkspaceMember($this->workspace, Roles::TEACHER);

    // Spec 043: the session's course is its calendar teacher's own.
    $course = Course::factory()->published()->create([
        'workspace_id' => $this->workspace->getKey(),
        'created_by' => $this->teacher->getKey(),
    ]);
    $this->session = billableSession($this->workspace, $this->teacher, $course);
});

it('lets the calendar teacher and the owner host, and refuses a colleague teacher', function (): void {
    expect(Gate::forUser($this->teacher)->allows('host', $this->session))->toBeTrue()
        ->and(Gate::forUser($this->owner)->allows('host', $this->session))->toBeTrue()
        ->and(Gate::forUser($this->colleague)->allows('host', $this->session))->toBeFalse();
});

it('keeps a colleague teacher out of the room door', function (): void {
    $this->setCurrentWorkspace($this->workspace, $this->colleague);
    Sanctum::actingAs($this->colleague);

    $this->postJson("/api/v1/class-sessions/{$this->session->uuid}/join")->assertForbidden();
    $this->postJson("/api/v1/class-sessions/{$this->session->uuid}/host/mute-all")->assertForbidden();
});

/** Puts one person in the room for the whole hour, the teacher nowhere. */
function taughtAlone(object $test, $host): void
{
    app(OpenBroadcastRoom::class)->handle($test->session->refresh());
    app(RecordPresencePing::class)->handle($test->session->refresh(), $host);

    Attendance::query()
        ->where('class_session_id', $test->session->getKey())
        ->where('student_user_id', $host->getKey())
        ->update(['stay_seconds' => 3600]);

    app(CloseClassSession::class)->handle($test->session->refresh());
}

it('counts the hour delivered when the teacher\'s own assistant teaches it alone', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->appointAssistant($assistant, $this->teacher);
    // The room's door lets an assistant host only with this permission.
    $assistant->givePermissionTo(Permissions::SESSIONS_HOST);

    taughtAlone($this, $assistant);

    expect($this->session->refresh()->delivered_at)->not->toBeNull();
});

it('does not count an hour taught alone by a colleague\'s assistant (spec 043)', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $this->appointAssistant($assistant, $this->colleague);

    taughtAlone($this, $assistant);

    expect($this->session->refresh()->delivered_at)->toBeNull();
});

it('counts the hour delivered when the owner teaches it alone', function (): void {
    taughtAlone($this, $this->owner);

    expect($this->session->refresh()->delivered_at)->not->toBeNull();
});

it('never counts a colleague teacher\'s stay as delivering the hour', function (): void {
    taughtAlone($this, $this->colleague);

    expect($this->session->refresh()->delivered_at)->toBeNull();
});

it('never counts an assistant confined to other courses as delivering the hour', function (): void {
    $assistant = $this->addWorkspaceMember($this->workspace, Roles::ASSISTANT_TEACHER);
    $other = Course::factory()->published()->create(['workspace_id' => $this->workspace->getKey()]);
    $assignment = AssistantAssignment::factory()->create([
        'workspace_id' => $this->workspace->getKey(),
        'assistant_user_id' => $assistant->getKey(),
    ]);
    AssistantScope::query()->create(['assistant_assignment_id' => $assignment->getKey(), 'course_id' => $other->getKey()]);

    taughtAlone($this, $assistant);

    expect($this->session->refresh()->delivered_at)->toBeNull();
});
