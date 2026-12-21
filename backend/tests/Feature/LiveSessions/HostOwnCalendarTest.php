<?php

declare(strict_types=1);

use App\Modules\Courses\Models\Course;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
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

    $course = Course::factory()->published()->create(['workspace_id' => $this->workspace->getKey()]);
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
