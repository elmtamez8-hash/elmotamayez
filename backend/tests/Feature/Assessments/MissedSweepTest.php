<?php

declare(strict_types=1);

use App\Modules\Assessments\Actions\GrantAccommodation;
use App\Modules\Assessments\Actions\GrantExtension;
use App\Modules\Assessments\Actions\SubmitAssignment;
use App\Modules\Assessments\Jobs\MarkMissedSubmissionsJob;
use App\Modules\Assessments\Models\Assignment;
use App\Modules\Assessments\Models\Submission;
use App\Modules\Assessments\Support\ApplyAccommodation;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/*
| FR-051. The deadline passes and the register writes itself.
*/

it('writes a missed row per student, each with a real uuid', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $first = $this->addWorkspaceMember($workspace);
    $second = $this->addWorkspaceMember($workspace);

    [$assignment, $course] = courseAssignment($workspace, $owner, $first, ['due_at' => now()->subDay()]);
    $this->createEnrollment($workspace, $course, $second);

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    $rows = Submission::query()->withoutWorkspaceScope()->where('assignment_id', $assignment->getKey())->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('state')->unique()->all())->toBe([Submission::STATE_MISSED]);

    /*
    | ⚠️ THE UUIDs ARE THE ASSERTION. `insertOrIgnore` boots no model, so
    | `HasUuid` never fires — and on MySQL the resulting NOT NULL violation is
    | DOWNGRADED TO A WARNING and `''` is stored. After that, every later
    | submission on the platform collides with that row on `unique(uuid)`, is
    | read as "already recorded", and is silently skipped: the sweep stops after
    | one row while reporting success, for ever. SQLite would not reproduce it,
    | which is exactly why the column is checked rather than assumed.
    */
    foreach ($rows as $row) {
        expect($row->uuid)->not->toBe('')
            ->and($row->uuid)->toMatch('/^[0-9a-f-]{36}$/i');
    }

    // Idempotent: a second night writes nothing new rather than colliding.
    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    expect(DB::table('submissions')->where('assignment_id', $assignment->getKey())->count())->toBe(2);
});

it('never writes over work that was handed in', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $student = $this->addWorkspaceMember($workspace);
    [$assignment] = courseAssignment($workspace, $owner, $student, [
        'due_at' => now()->subHour(),
        'late_policy' => Assignment::LATE_ACCEPT,
    ]);

    $submitted = app(SubmitAssignment::class)->handle($assignment, $student, 'متأخر لكنه موجود.');

    expect($submitted->state)->toBe(Submission::STATE_LATE);

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    /*
    | ⚠️ A BLIND UPDATE HERE ERASES WORK. The row exists and its deadline has
    | passed; writing `missed` over it throws away a hand-in the teacher would
    | then never see, and the student's only evidence that they did it.
    */
    expect($submitted->refresh()->state)->toBe(Submission::STATE_LATE)
        ->and($submitted->submitted_at)->not->toBeNull()
        ->and($submitted->answer_text)->toBe('متأخر لكنه موجود.');
});

it('leaves alone the student who was given longer', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $extended = $this->addWorkspaceMember($workspace);
    $accommodated = $this->addWorkspaceMember($workspace);
    $ordinary = $this->addWorkspaceMember($workspace);

    [$assignment, $course] = courseAssignment($workspace, $owner, $extended, ['due_at' => now()->subDay()]);
    $this->createEnrollment($workspace, $course, $accommodated);
    $this->createEnrollment($workspace, $course, $ordinary);

    // One by an explicit extension on this assignment…
    app(GrantExtension::class)->handle($assignment, $owner, $extended, now()->addDays(2));

    // …and one by the standing arrangement, which the sweep must consult too.
    app(GrantAccommodation::class)->handle(
        (int) $workspace->getKey(),
        $owner,
        $accommodated,
        extraTimePct: 0,
        extendedDays: 3,
        reason: 'ترتيبٌ قائم.',
    );

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    $stateOf = fn ($user): ?string => Submission::query()
        ->withoutWorkspaceScope()
        ->where('assignment_id', $assignment->getKey())
        ->where('student_user_id', $user->getKey())
        ->value('state');

    /*
    | ⚠️ THE FIRST PERSON THE SWEEP WOULD HAVE HURT IS THE ONE IT WAS SUPPOSED TO
    | PROTECT. A `missed` stamp on the night of the original deadline is then read
    | by US7's unlock gate, which shuts the next session on a student who was
    | told, in writing, that they had until Thursday.
    */
    expect($stateOf($extended))->toBe(Submission::STATE_PENDING)
        ->and($stateOf($accommodated))->toBeNull()
        ->and($stateOf($ordinary))->toBe(Submission::STATE_MISSED);
});

it('marks the row once the extension itself has run out', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $student = $this->addWorkspaceMember($workspace);
    [$assignment] = courseAssignment($workspace, $owner, $student, ['due_at' => now()->subDays(5)]);

    app(GrantExtension::class)->handle($assignment, $owner, $student, now()->addMinutes(5));

    $row = Submission::query()
        ->where('assignment_id', $assignment->getKey())
        ->where('student_user_id', $student->getKey())
        ->sole();

    // The extension lapses without a hand-in.
    $row->forceFill(['extension_until' => now()->subMinute()])->save();

    expect($row->state)->toBe(Submission::STATE_PENDING);

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    expect($row->refresh()->state)->toBe(Submission::STATE_MISSED)
        ->and($row->submitted_at)->toBeNull();
});

/*
| The commonest extension of all: the student missed the date, then asked.
|
| `GrantExtension` used `firstOrCreate` with `pending` on INSERT only, so a row
| the sweep had already marked `missed` kept that verdict under a fresh date —
| the teacher's screen said nothing was handed in beside the extension they had
| just granted, and the unlock gate (which reads `state`) still shut the next
| session.
*/
it('reopens a row the sweep already marked missed when an extension is granted', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $student = $this->addWorkspaceMember($workspace);
    [$assignment] = courseAssignment($workspace, $owner, $student, ['due_at' => now()->subDay()]);

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    $row = Submission::query()
        ->where('assignment_id', $assignment->getKey())
        ->where('student_user_id', $student->getKey())
        ->sole();

    expect($row->state)->toBe(Submission::STATE_MISSED);

    app(GrantExtension::class)->handle($assignment, $owner, $student, now()->addDays(2));

    expect($row->refresh()->state)->toBe(Submission::STATE_PENDING)
        ->and($row->extension_until)->not->toBeNull();

    // And the next night leaves it alone: the new date has not passed.
    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    expect($row->refresh()->state)->toBe(Submission::STATE_PENDING);
});

/*
| The accommodation lookup is the sweep's only per-student query, and it used to
| run for every enrolled student on every past-due assignment every night —
| including the students who already have a row, for whom both branches
| `continue` anyway. And `??=` re-asks a memoised NULL, so the usual answer
| («no arrangement») was never cached at all.
*/
it('asks for a student accommodation once per workspace, and never for a student already recorded', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    $first = $this->addWorkspaceMember($workspace);
    $second = $this->addWorkspaceMember($workspace);

    [, $course] = courseAssignment($workspace, $owner, $first, ['due_at' => now()->subDays(3)]);
    $this->createEnrollment($workspace, $course, $second);

    foreach ([2, 1] as $daysAgo) {
        Assignment::factory()->published()->create([
            'workspace_id' => $workspace->getKey(),
            'course_id' => $course->getKey(),
            'created_by' => $owner->getKey(),
            'due_at' => now()->subDays($daysAgo),
        ]);
    }

    $accommodationReads = 0;
    DB::listen(function ($query) use (&$accommodationReads): void {
        if (str_contains($query->sql, 'from "accommodations"')) {
            $accommodationReads++;
        }
    });

    // First night: three assignments × two students, but two students to ask about.
    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    expect($accommodationReads)->toBe(2)
        ->and(Submission::query()->withoutWorkspaceScope()->count())->toBe(6);

    // Second night: every expected student already has a row — nobody to ask about.
    $accommodationReads = 0;
    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    expect($accommodationReads)->toBe(0);
});

/*
| ⚠️ ONE `ApplyAccommodation` SERVES EVERY WORKSPACE THE SWEEP WALKS, so its memo
| must be keyed by the workspace as well as the student. Keyed by the student
| alone, an arrangement granted in one workspace was handed to the same student's
| enrolment in another, and the sweep spared them there too.
*/
it('never lends one workspace arrangement to the same student in another', function (): void {
    [$granting, $grantingOwner] = $this->createWorkspaceWithOwner();
    [$other, $otherOwner] = $this->createWorkspaceWithOwner();

    $student = $this->addWorkspaceMember($granting);
    $this->addWorkspaceMember($other, user: $student);

    $this->setCurrentWorkspace($granting, $grantingOwner);
    [$grantingAssignment] = courseAssignment($granting, $grantingOwner, $student, ['due_at' => now()->subDay()]);

    app(GrantAccommodation::class)->handle(
        (int) $granting->getKey(),
        $grantingOwner,
        $student,
        extraTimePct: 0,
        extendedDays: 3,
        reason: 'ترتيبٌ قائم هنا فقط.',
    );

    $this->setCurrentWorkspace($other, $otherOwner);
    [$otherAssignment] = courseAssignment($other, $otherOwner, $student, ['due_at' => now()->subDay()]);

    app(MarkMissedSubmissionsJob::class)->handle(app(WorkspaceContext::class), app(ApplyAccommodation::class));

    $stateOn = fn (Assignment $assignment): ?string => Submission::query()
        ->withoutWorkspaceScope()
        ->where('assignment_id', $assignment->getKey())
        ->where('student_user_id', $student->getKey())
        ->value('state');

    expect($stateOn($grantingAssignment))->toBeNull()
        ->and($stateOn($otherAssignment))->toBe(Submission::STATE_MISSED);
});
