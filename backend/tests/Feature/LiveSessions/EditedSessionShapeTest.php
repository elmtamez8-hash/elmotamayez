<?php

declare(strict_types=1);

use App\Modules\Courses\Models\Course;
use App\Modules\Learning\Models\Cohort;
use App\Modules\LiveSessions\Actions\AssignSessionsToCohort;
use App\Modules\LiveSessions\Actions\UpdateClassSession;
use App\Modules\LiveSessions\Enums\ClassSessionType;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;

/*
| Settlement reads the rate off the session's TYPE and pays it once per charged
| seat, so a session of twenty seats typed «individual» pays the individual rate
| twenty times. Scheduling refused that shape; editing and group assignment did not.
*/
beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $teacher = TeacherProfile::factory()->create(['user_id' => $this->owner->getKey()]);
    $this->course = Course::factory()->published()->create([
        'workspace_id' => $this->workspace->getKey(),
        'created_by' => $this->owner->getKey(),
    ]);
    $this->cohortId = groupCohortIdFor((int) $this->course->getKey(), (int) $this->workspace->getKey());

    $this->make = fn (ClassSessionType $type, int $seats, ?int $cohortId = null): ClassSession => tap(
        ClassSession::factory()->create([
            'teacher_profile_id' => $teacher->getKey(),
            'course_id' => $this->course->getKey(),
            'type' => $type,
            'seats_total' => $seats,
        ]),
        fn (ClassSession $session) => $session->forceFill(['cohort_id' => $cohortId])->save(),
    );
});

it('refuses an edit that leaves a shape scheduling would refuse', function (ClassSessionType $type, int $seats, bool $grouped, array $edit): void {
    $session = ($this->make)($type, $seats, $grouped ? $this->cohortId : null);

    expect(fn () => app(UpdateClassSession::class)->handle($session, $edit))->toThrow(DomainException::class);

    expect($session->refresh()->type)->toBe($type)
        ->and($session->seats_total)->toBe($seats);
})->with([
    'group of eight retyped individual' => [ClassSessionType::Group, 8, false, ['type' => 'individual']],
    'individual widened to twenty' => [ClassSessionType::Individual, 1, false, ['seats_total' => 20]],
    'both at once' => [ClassSessionType::Group, 8, false, ['type' => 'individual', 'seats_total' => 20]],
    'a group lesson turned individual inside its group' => [ClassSessionType::Group, 8, true, ['type' => 'individual', 'seats_total' => 1]],
    'an individual turned group with no group' => [ClassSessionType::Individual, 1, false, ['type' => 'group', 'seats_total' => 8]],
]);

it('still edits a row that predates the rule when neither field moves', function (): void {
    $session = ($this->make)(ClassSessionType::Individual, 5);

    $edited = app(UpdateClassSession::class)->handle($session, ['title' => 'مراجعة', 'type' => 'individual', 'seats_total' => 5]);

    expect($edited->title)->toBe('مراجعة');
});

it('refuses an individual session for a group, and does not offer it one', function (): void {
    $individual = ($this->make)(ClassSessionType::Individual, 1);
    $group = ($this->make)(ClassSessionType::Group, 8);
    $this->actingAs($this->owner, 'sanctum')
        ->getJson("/api/v1/manage/courses/{$this->course->uuid}/unassigned-sessions")
        ->assertOk()
        ->assertJsonPath('meta.total_hidden', 2)
        ->assertJsonPath('meta.assignable', 1)
        ->assertJsonPath('meta.already_held', 0)
        ->assertJsonPath('data.0.uuid', $group->uuid);

    $uuid = (string) Cohort::query()->whereKey($this->cohortId)->value('uuid');

    expect(fn () => app(AssignSessionsToCohort::class)->handle($this->course, $uuid, [$individual->uuid]))
        ->toThrow(DomainException::class)
        ->and(app(AssignSessionsToCohort::class)->handle($this->course, $uuid, [$group->uuid]))->toBe(1)
        ->and($individual->refresh()->cohort_id)->toBeNull();
});
