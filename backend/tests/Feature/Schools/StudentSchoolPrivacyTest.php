<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Courses\Models\Course;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Learning\Models\Cohort;
use App\Modules\Learning\Models\CohortMembership;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Schools\Models\School;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| Spec 041 · T040 · FR-021 — a teacher never sees their students' school.
|
| The school is a fact about the student across the whole platform, so ONE
| school is read by TWO teachers here: a door that joined the profile would
| hand it to both. Every door is asserted twice — the student IS in the payload
| (or the absence below proves nothing), then the school's marker is NOT.
|
| ⚠️ THE MARKER IS ASCII. `getContent()` escapes non-ASCII, so an Arabic needle
| is never found and its absence is vacuously true (testing.md).
*/

beforeEach(function (): void {
    $this->marker = 'PRIVACYMARK-'.Str::random(6);

    $school = School::factory()->withStages('secondary')->create(['name' => $this->marker]);

    $this->student = User::factory()->create(['first_name' => 'Privacyfirst', 'last_name' => 'Studentlast']);
    $this->classmate = User::factory()->create(['first_name' => 'Classmatefirst', 'last_name' => 'Peer']);

    StudentProfile::query()->create([
        'user_id' => $this->student->getKey(),
        'school_id' => $school->getKey(),
    ]);

    $this->sides = [];

    foreach (['A', 'B'] as $label) {
        [$workspace, $owner] = $this->createWorkspaceWithOwner(['name' => 'Academy '.$label]);
        $this->setCurrentWorkspace($workspace, $owner);

        $profile = TeacherProfile::factory()->create(['user_id' => $owner->getKey()]);
        $course = Course::factory()->published()->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $owner->getKey(),
            'course_type' => Course::TYPE_GROUP,
        ]);

        $cohort = Cohort::factory()->create([
            'workspace_id' => $workspace->getKey(),
            'course_id' => $course->getKey(),
            'created_by' => $owner->getKey(),
        ]);

        foreach ([$this->student, $this->classmate] as $learner) {
            Enrollment::create([
                'workspace_id' => $workspace->getKey(),
                'course_id' => $course->getKey(),
                'student_user_id' => $learner->getKey(),
                'source' => 'manual',
                'status' => 'active',
                'progress_pct' => 0,
                'enrolled_at' => now(),
            ]);

            CohortMembership::query()->create([
                'workspace_id' => $workspace->getKey(),
                'cohort_id' => $cohort->getKey(),
                'course_id' => $course->getKey(),
                'student_user_id' => $learner->getKey(),
                'joined_at' => now(),
            ]);
        }

        // The members list reads `workspace_members`, which carries student rows.
        $workspace->members()->attach($this->student->getKey(), ['role' => Roles::STUDENT, 'joined_at' => now()]);

        $session = ClassSession::factory()->create([
            'teacher_profile_id' => $profile->getKey(),
            'course_id' => $course->getKey(),
            'starts_at' => CarbonImmutable::now()->addMinutes(5),
            'ends_at' => CarbonImmutable::now()->addMinutes(65),
        ]);

        SessionBooking::create([
            'workspace_id' => $workspace->getKey(),
            'class_session_id' => $session->getKey(),
            'student_user_id' => $this->student->getKey(),
            'status' => 'booked',
            'is_billable' => true,
            'booked_at' => now(),
        ]);

        $this->sides[$label] = compact('workspace', 'owner', 'cohort', 'session');
    }

    // One guardian link — platform-owned, so both teachers read the same row.
    $this->relation = ParentStudentRelation::factory()->create([
        'student_user_id' => $this->student->getKey(),
        'student_name' => $this->student->name,
    ]);

    // The private thread, opened by the student through the shipped endpoint.
    foreach ($this->sides as $side) {
        $this->asGuest();
        Sanctum::actingAs($this->student);

        $this->postJson('/api/v1/conversations', [
            'body' => 'hello teacher',
            'workspace' => $side['workspace']->uuid,
        ])->assertCreated();
    }
});

/** Read a door as this side's teacher, with the context their own request would resolve. */
function privacySchoolAsTeacher(array $side): void
{
    // Inlined rather than `asGuest()` / `setCurrentWorkspace()`: both are protected
    // methods of the test case, and this is a global function.
    app()->forgetInstance(WorkspaceContext::class);
    app()->instance(WorkspaceContext::class, new WorkspaceContext);

    $side['owner']->forceFill(['last_workspace_id' => $side['workspace']->getKey()])->save();
    app(WorkspaceContext::class)->set($side['workspace']);

    Sanctum::actingAs($side['owner']);
}

it('keeps the school out of the teacher\'s group members list', function (): void {
    foreach ($this->sides as $side) {
        privacySchoolAsTeacher($side);

        $response = $this->getJson('/api/v1/manage/cohorts/'.$side['cohort']->uuid.'/members')->assertOk();

        expect(collect($response->json('data'))->pluck('uuid'))->toContain($this->student->uuid)
            ->and($response->getContent())->not->toContain($this->marker);
    }
});

it('keeps the school out of the classmates\' group roster', function (): void {
    // `ReadCohortRoster` answers current MEMBERS only (a teacher is refused it),
    // so its reader here is a classmate — the person it exists to serve.
    foreach ($this->sides as $side) {
        $this->asGuest();
        Sanctum::actingAs($this->classmate);

        $response = $this->getJson('/api/v1/cohorts/'.$side['cohort']->uuid.'/roster')->assertOk();

        expect(collect($response->json('members'))->pluck('uuid'))->toContain($this->student->uuid)
            ->and($response->getContent())->not->toContain($this->marker);
    }
});

it('keeps the school out of the session roster the host reads', function (): void {
    foreach ($this->sides as $side) {
        privacySchoolAsTeacher($side);

        $response = $this->getJson('/api/v1/class-sessions/'.$side['session']->uuid.'/participants')->assertOk();

        expect(collect($response->json('data'))->pluck('uuid'))->toContain($this->student->uuid)
            ->and($response->getContent())->not->toContain($this->marker);
    }
});

it('keeps the school out of the guardian link a teacher reads', function (): void {
    foreach ($this->sides as $side) {
        privacySchoolAsTeacher($side);

        $response = $this->getJson('/api/v1/family/relations/'.$this->relation->uuid)->assertOk();

        expect($response->json('student_name'))->toBe($this->student->name)
            ->and($response->getContent())->not->toContain($this->marker);
    }
});

it('keeps the school out of the teacher\'s conversation list', function (): void {
    foreach ($this->sides as $side) {
        privacySchoolAsTeacher($side);

        $response = $this->getJson('/api/v1/conversations')->assertOk();

        expect($response->getContent())->toContain('Privacyfirst')
            ->and($response->getContent())->not->toContain($this->marker);
    }
});

it('keeps the school out of the workspace members list', function (): void {
    foreach ($this->sides as $side) {
        privacySchoolAsTeacher($side);

        $response = $this->getJson('/api/v1/workspaces/'.$side['workspace']->uuid.'/members')->assertOk();

        expect(collect($response->json('data'))->pluck('uuid'))->toContain($this->student->uuid)
            ->and($response->getContent())->not->toContain($this->marker);
    }
});
