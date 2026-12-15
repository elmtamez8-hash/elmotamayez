<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Compliance\Jobs\RunRetentionSweepJob;
use App\Modules\Compliance\Models\LegalHold;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Identity\Support\IdentityPersonalData;
use App\Modules\Marketplace\Models\SchoolYearTrack;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolLink;
use App\Modules\Schools\Models\SchoolLinkReport;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Support\SchoolsPersonalData;
use App\Shared\Data\DataSubject;
use App\Shared\Support\ErasureMode;
use App\Shared\Support\ExpiryBehaviour;
use App\Shared\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Spec 041 · T070 · A9 — what the schools feature holds about a person, and what
| export, erasure and the nightly sweep do with it.
|
| Four categories: Identity's `student_school` (two columns on
| `student_profiles`) and the Schools module's three `Delete` categories.
| Every erase and expire case carries a SECOND person whose rows must survive,
| so a predicate that dropped its owner condition shows up as a missing row.
|
| ⛔ AGES ARE WRITTEN BY QUERY, never inside `create()` — the same rule as
| `AuthSessionRetentionTest`: a fixture that is not actually old proves nothing
| about a sweep.
*/

/** Every chunk the owner yields, merged per category. */
function schoolsExportRows(object $owner, User $user): array
{
    $rows = [];
    foreach ($owner->export(new DataSubject(user: $user)) as $category => $chunk) {
        $rows[$category] = [...($rows[$category] ?? []), ...$chunk];
    }

    return $rows;
}

function schoolsAgeRow(string $table, int $id, string $column, int $daysAgo): void
{
    DB::table($table)->where('id', $id)->update([$column => now()->subDays($daysAgo)]);
}

function schoolsTeacherProfile(User $teacher): TeacherProfile
{
    [$workspace] = test()->createWorkspaceWithOwner();

    return app(WorkspaceContext::class)->forWorkspace($workspace, fn () => TeacherProfile::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'user_id' => $teacher->getKey(),
    ]));
}

beforeEach(function (): void {
    $this->owner = new SchoolsPersonalData;
    $this->student = User::factory()->create();
    $this->other = User::factory()->create();
    $this->school = School::factory()->create(['name' => 'مدرسة الاختبار']);
});

// ── student_school (Identity) ────────────────────────────────────────────

it('exports the student s school and track by name, and erases both columns', function (): void {
    $track = SchoolYearTrack::factory()->create(['name' => 'علمي']);

    StudentProfile::query()->create([
        'user_id' => $this->student->getKey(),
        'school_id' => $this->school->getKey(),
        'school_year_track_id' => $track->getKey(),
    ]);

    $rows = schoolsExportRows(new IdentityPersonalData, $this->student);

    expect($rows['student_school'])->toBe([['school' => 'مدرسة الاختبار', 'track' => 'علمي']]);

    (new IdentityPersonalData)->erase(new DataSubject(user: $this->student), ErasureMode::Anonymise, 100);

    $profile = StudentProfile::query()->where('user_id', $this->student->getKey())->sole();
    expect($profile->school_id)->toBeNull()
        ->and($profile->school_year_track_id)->toBeNull();
});

it('answers student_school with an empty file when nothing is stored', function (): void {
    StudentProfile::query()->create(['user_id' => $this->student->getKey()]);

    expect(schoolsExportRows(new IdentityPersonalData, $this->student))
        ->toHaveKey('student_school')
        ->and(schoolsExportRows(new IdentityPersonalData, $this->student)['student_school'])->toBe([]);
});

// ── the Schools module's three categories ────────────────────────────────

it('exports the person s suggestions, reports and teaching schools — and nobody else s', function (): void {
    SchoolSuggestion::factory()->create(['student_user_id' => $this->student->getKey(), 'name' => 'مدرسة الوكرة']);
    SchoolSuggestion::factory()->create(['student_user_id' => $this->other->getKey(), 'name' => 'مدرسة أخرى']);

    $link = SchoolLink::factory()->create(['title' => 'كتب الصف الثامن']);
    SchoolLinkReport::factory()->create(['school_link_id' => $link->id, 'reporter_user_id' => $this->student->getKey()]);
    SchoolLinkReport::factory()->create(['reporter_user_id' => $this->other->getKey()]);

    $profile = schoolsTeacherProfile($this->student);
    DB::table('school_teacher')->insert(['teacher_profile_id' => $profile->id, 'school_id' => $this->school->id]);
    DB::table('school_teacher')->insert(['teacher_profile_id' => schoolsTeacherProfile($this->other)->id, 'school_id' => School::factory()->create()->id]);

    $rows = schoolsExportRows($this->owner, $this->student);

    expect(array_column($rows['school_suggestion'], 'name'))->toBe(['مدرسة الوكرة'])
        ->and($rows['school_suggestion'][0]['status'])->toBe('pending')
        ->and(array_column($rows['broken_link_report'], 'link_title'))->toBe(['كتب الصف الثامن'])
        ->and(array_column($rows['teacher_school'], 'school'))->toBe(['مدرسة الاختبار']);
});

/*
| ⚠️ A TEACHER WHO LEFT is the person most likely to ask, and `TeacherProfile`
| carries soft deletes and `BelongsToWorkspace` — either would hide their rows
| from a model read. Both walks join the table instead.
*/
it('reaches a soft-deleted teacher profile s schools on export and erasure', function (): void {
    $profile = schoolsTeacherProfile($this->student);
    DB::table('school_teacher')->insert(['teacher_profile_id' => $profile->id, 'school_id' => $this->school->id]);
    DB::table('teacher_profiles')->where('id', $profile->id)->update(['deleted_at' => now()]);

    expect(array_column(schoolsExportRows($this->owner, $this->student)['teacher_school'], 'school'))->toBe(['مدرسة الاختبار']);

    $processed = $this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Delete, 100);

    expect($processed)->toBe(1)
        ->and(DB::table('school_teacher')->count())->toBe(0);
});

it('deletes the person s rows in all three categories on erasure and leaves everybody else s', function (): void {
    SchoolSuggestion::factory()->create(['student_user_id' => $this->student->getKey()]);
    SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->student->getKey()]);
    $kept = SchoolSuggestion::factory()->create(['student_user_id' => $this->other->getKey()]);

    SchoolLinkReport::factory()->create(['reporter_user_id' => $this->student->getKey()]);
    $keptReport = SchoolLinkReport::factory()->create(['reporter_user_id' => $this->other->getKey()]);

    DB::table('school_teacher')->insert(['teacher_profile_id' => schoolsTeacherProfile($this->student)->id, 'school_id' => $this->school->id]);
    $otherProfile = schoolsTeacherProfile($this->other);
    DB::table('school_teacher')->insert(['teacher_profile_id' => $otherProfile->id, 'school_id' => $this->school->id]);

    $processed = $this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Delete, 100);

    expect($processed)->toBe(4)
        ->and(SchoolSuggestion::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(SchoolLinkReport::query()->pluck('id')->all())->toBe([$keptReport->id])
        ->and(DB::table('school_teacher')->pluck('teacher_profile_id')->all())->toBe([$otherProfile->id])
        // Converges: the second batch finds nothing left.
        ->and($this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Delete, 100))->toBe(0);
});

it('honours the batch limit across the three tables', function (): void {
    SchoolSuggestion::factory()->create(['student_user_id' => $this->student->getKey()]);
    SchoolLinkReport::factory()->create(['reporter_user_id' => $this->student->getKey()]);
    SchoolLinkReport::factory()->create(['reporter_user_id' => $this->student->getKey()]);

    expect($this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Delete, 2))->toBe(2)
        ->and($this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Delete, 2))->toBe(1)
        ->and(SchoolLinkReport::query()->count())->toBe(0);
});

it('leaves everything when the mode is Retain', function (): void {
    SchoolSuggestion::factory()->create(['student_user_id' => $this->student->getKey()]);

    expect($this->owner->erase(new DataSubject(user: $this->student), ErasureMode::Retain, 100))->toBe(0)
        ->and(SchoolSuggestion::query()->count())->toBe(1);
});

/*
| The reviewer is a SECOND person on the row. Erasing the officer clears their
| name and keeps the decision; erasing nobody else's data touches it.
*/
it('nulls the officer s name on a decision when the officer is erased, and keeps the decision', function (): void {
    $officer = User::factory()->create();

    $suggestion = SchoolSuggestion::factory()->decided(SuggestionStatus::Approved)->create([
        'student_user_id' => $this->student->getKey(),
        'decided_by_user_id' => $officer->getKey(),
    ]);
    $report = SchoolLinkReport::factory()->resolved()->create([
        'reporter_user_id' => $this->student->getKey(),
        'resolved_by_user_id' => $officer->getKey(),
    ]);

    $this->owner->erase(new DataSubject(user: $officer), ErasureMode::Delete, 100);

    $suggestion->refresh();
    $report->refresh();

    expect($suggestion->decided_by_user_id)->toBeNull()
        ->and($suggestion->status)->toBe(SuggestionStatus::Approved)
        ->and($suggestion->decided_at)->not->toBeNull()
        ->and($report->resolved_by_user_id)->toBeNull()
        ->and($report->resolved_at)->not->toBeNull();
});

// ── expiry ───────────────────────────────────────────────────────────────

/*
| ⚠️ ONE CONDITION PER CASE (`testing.md`). The pending suggestion and the open
| report below carry an OLD decision/resolution stamp on purpose: without it the
| `decided_at`/`resolved_at` bound would spare them on its own, and deleting the
| status guard would leave the case green.
*/
it('expires decided suggestions and resolved reports a year after the decision, and nothing else', function (): void {
    $old = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->student->getKey()]);
    schoolsAgeRow('school_suggestions', $old->id, 'decided_at', 400);

    $recent = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->student->getKey()]);
    schoolsAgeRow('school_suggestions', $recent->id, 'decided_at', 30);

    $pending = SchoolSuggestion::factory()->create(['student_user_id' => $this->other->getKey()]);
    schoolsAgeRow('school_suggestions', $pending->id, 'decided_at', 400);

    $oldReport = SchoolLinkReport::factory()->resolved()->create(['reporter_user_id' => $this->student->getKey()]);
    schoolsAgeRow('school_link_reports', $oldReport->id, 'resolved_at', 400);

    $openReport = SchoolLinkReport::factory()->create(['reporter_user_id' => $this->other->getKey()]);
    schoolsAgeRow('school_link_reports', $openReport->id, 'resolved_at', 400);

    $before = CarbonImmutable::now()->subDays(365);

    expect($this->owner->expire('school_suggestion', $before, ExpiryBehaviour::Delete, 100))->toBe(1)
        ->and($this->owner->expire('broken_link_report', $before, ExpiryBehaviour::Delete, 100))->toBe(1)
        ->and($this->owner->expire('teacher_school', $before, ExpiryBehaviour::Delete, 100))->toBe(0)
        ->and(SchoolSuggestion::query()->orderBy('id')->pluck('id')->all())->toBe([$recent->id, $pending->id])
        ->and(SchoolLinkReport::query()->pluck('id')->all())->toBe([$openReport->id]);
});

it('spares the rows of an exempt subject and still expires everybody else s', function (): void {
    $held = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->student->getKey()]);
    $free = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->other->getKey()]);
    $heldReport = SchoolLinkReport::factory()->resolved()->create(['reporter_user_id' => $this->student->getKey()]);
    $freeReport = SchoolLinkReport::factory()->resolved()->create(['reporter_user_id' => $this->other->getKey()]);

    foreach ([$held, $free] as $row) {
        schoolsAgeRow('school_suggestions', $row->id, 'decided_at', 400);
    }
    foreach ([$heldReport, $freeReport] as $row) {
        schoolsAgeRow('school_link_reports', $row->id, 'resolved_at', 400);
    }

    $before = CarbonImmutable::now()->subDays(365);
    $exempt = [(int) $this->student->getKey()];

    $this->owner->expire('school_suggestion', $before, ExpiryBehaviour::Delete, 100, $exempt);
    $this->owner->expire('broken_link_report', $before, ExpiryBehaviour::Delete, 100, $exempt);

    expect(SchoolSuggestion::query()->pluck('id')->all())->toBe([$held->id])
        ->and(SchoolLinkReport::query()->pluck('id')->all())->toBe([$heldReport->id]);
});

/*
| The same exemption, reached the way production reaches it: a hold row and the
| nightly sweep, which resolves the held ids and passes them down.
*/
it('keeps a held student s old suggestion through the nightly sweep', function (): void {
    $held = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->student->getKey()]);
    $free = SchoolSuggestion::factory()->decided()->create(['student_user_id' => $this->other->getKey()]);
    schoolsAgeRow('school_suggestions', $held->id, 'decided_at', 400);
    schoolsAgeRow('school_suggestions', $free->id, 'decided_at', 400);

    LegalHold::query()->create([
        'subject_user_id' => $this->student->getKey(),
        'reason' => 'أمر قضائي',
        'placed_by_user_id' => User::factory()->create()->getKey(),
        'placed_at' => now(),
    ]);

    RunRetentionSweepJob::dispatchSync();

    expect(SchoolSuggestion::query()->pluck('id')->all())->toBe([$held->id]);
});
