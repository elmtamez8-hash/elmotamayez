<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Identity\Models\StudentProfile;
use App\Modules\Notifications\Support\NotificationType;
use App\Modules\Schools\Actions\ApproveSchoolSuggestion;
use App\Modules\Schools\Actions\MergeSchoolSuggestion;
use App\Modules\Schools\Actions\RejectSchoolSuggestion;
use App\Modules\Schools\Actions\SuggestSchool;
use App\Modules\Schools\Enums\SuggestionStatus;
use App\Modules\Schools\Filament\Resources\SchoolSuggestionResource;
use App\Modules\Schools\Filament\Resources\SchoolSuggestionResource\Pages\ListSchoolSuggestions;
use App\Modules\Schools\Models\School;
use App\Modules\Schools\Models\SchoolSuggestion;
use App\Modules\Schools\Support\SchoolNameNormalizer;
use App\Modules\Schools\Support\SuggestionGroups;
use App\Modules\Tenancy\Support\Roles;
use App\Shared\Contracts\SchoolDirectory;
use App\Shared\Support\WorkspaceContext;
use Database\Seeders\NotificationTemplateSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Spec 041 · US3 — «مدارس مقترحة» in `/admin`: approve, merge, reject, and the
| students told (T046, research A3/A7).
|
| ⚠️ EVERY FIXTURE IS IN `ZZ`. Fifteen Qatari schools are seeded by migration,
| so a duplicate-name or «schools of this country» assertion in `QA` would be
| decided by the seed, not by the test.
|
| ⚠️ THE REFUSAL READER IS A FINANCE OFFICER WHO OWNS A WORKSPACE, across two
| workspaces (tasks.md «Panel test reader»). A plain workspace owner is stopped
| at the panel's own door, so a test with one would prove nothing about this
| screen.
|
| ⚠️ MySQL NOTE — `SuggestionGroups::query()` selects only grouped columns and
| aggregates, and the table sorts by the alias `oldest_at` with
| `defaultKeySort(false)`. SQLite accepts a bare column beside a GROUP BY and
| MySQL's ONLY_FULL_GROUP_BY does not, so this suite going green does NOT prove
| the query is MySQL-safe; keep every new column grouped or aggregated.
*/

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    (new NotificationTemplateSeeder)->run();

    [$this->home, $this->homeOwner] = $this->createWorkspaceWithOwner(['name' => 'Home Academy']);
    [$this->away] = $this->createWorkspaceWithOwner(['name' => 'Away Academy']);

    // `schools.manage` is in no role array: the super admin is the reviewer.
    $this->admin = User::factory()->create(['is_super_admin' => true]);
    $this->admin->forceFill(['last_workspace_id' => $this->home->getKey()])->save();

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

/** A student with a profile row — the row the link writes. */
function reviewStudent(?int $schoolId = null): User
{
    $student = User::factory()->create(['platform_role' => 'student']);

    StudentProfile::query()->create(['user_id' => $student->getKey(), 'grade_level_slug' => 'preparatory']);

    if ($schoolId !== null) {
        DB::table('student_profiles')->where('user_id', $student->getKey())->update(['school_id' => $schoolId]);
    }

    return $student;
}

function reviewSuggest(User $student, string $name, string $stage = 'preparatory'): SchoolSuggestion
{
    return app(SuggestSchool::class)->handle($student, $name, 'ZZ', $stage);
}

function reviewSchoolOf(User $student): ?int
{
    $id = DB::table('student_profiles')->where('user_id', $student->getKey())->value('school_id');

    return $id === null ? null : (int) $id;
}

/** @return list<int> the pending ids of the one group of `$name`, read the way the screen reads them */
function reviewGroupIds(string $name = 'الوكرة', string $stage = 'preparatory'): array
{
    $row = new SchoolSuggestion;
    // Normalised here, so a caller writes the name as a person would («الوكرة», not «الوكره»).
    $row->forceFill(['normalized_name' => SchoolNameNormalizer::normalize($name), 'stage_slug' => $stage, 'country' => 'ZZ']);

    return SuggestionGroups::pendingIdsOf($row);
}

/** @return list<int> recipients of `school_suggestion_decided`, sorted */
function reviewNotified(): array
{
    return DB::table('notifications')
        ->where('type', NotificationType::SchoolSuggestionDecided->value)
        ->orderBy('recipient_user_id')
        ->pluck('recipient_user_id')
        ->map(fn (mixed $id): int => (int) $id)
        ->all();
}

/** @param list<User> $users  @return list<int> */
function reviewIds(array $users): array
{
    $ids = array_map(fn (User $user): int => (int) $user->getKey(), $users);
    sort($ids);

    return $ids;
}

/** The three spellings of one school (the story's Independent Test). */
function reviewThreeWakra(): array
{
    $a = reviewStudent();
    $b = reviewStudent();
    $c = reviewStudent();

    reviewSuggest($a, 'مدرسة الوكرة');
    reviewSuggest($b, 'مدرسه الوكره');
    reviewSuggest($c, 'الوكرة');

    return [$a, $b, $c];
}

// ─── The group ──────────────────────────────────────────────────────────────

it('groups three spellings of one school into one row with its student count', function (): void {
    reviewThreeWakra();
    // Another stage is another group, even with the same name.
    reviewSuggest(reviewStudent(), 'الوكرة', 'secondary');

    $groups = SuggestionGroups::query()->get();

    expect($groups)->toHaveCount(2)
        ->and((int) $groups->firstWhere('stage_slug', 'preparatory')?->getAttribute('students_count'))->toBe(3)
        ->and((int) $groups->firstWhere('stage_slug', 'secondary')?->getAttribute('students_count'))->toBe(1)
        ->and(SchoolSuggestionResource::pendingCount())->toBe(2);

    // The screen itself runs the grouped query, sorted by its alias.
    $this->actingAs($this->admin);

    Livewire::test(ListSchoolSuggestions::class)->assertCountTableRecords(2);
});

// ─── Approve ────────────────────────────────────────────────────────────────

it('approves a group: one school, its stages, and all three students linked', function (): void {
    $students = reviewThreeWakra();

    $school = app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds(), 'مدرسة الوكرة الإعدادية', ['preparatory', 'secondary']);

    expect(School::query()->where('country', 'ZZ')->count())->toBe(1)
        ->and($school->country)->toBe('ZZ')
        ->and($school->slug)->toBeNull()
        ->and($school->stages()->pluck('slug')->sort()->values()->all())->toBe(['preparatory', 'secondary']);

    foreach ($students as $student) {
        expect(reviewSchoolOf($student))->toBe((int) $school->getKey());
    }

    $rows = SchoolSuggestion::query()->get();

    expect($rows->pluck('status')->unique()->all())->toBe([SuggestionStatus::Approved])
        ->and($rows->whereNotNull('pending_student_user_id'))->toHaveCount(0)
        ->and($rows->pluck('school_id')->unique()->all())->toBe([(int) $school->getKey()])
        ->and($rows->pluck('decided_by_user_id')->unique()->all())->toBe([(int) $this->admin->getKey()])
        ->and(SchoolSuggestionResource::pendingCount())->toBe(0);
});

it('approves from the panel through the same Action', function (): void {
    $students = reviewThreeWakra();
    $this->actingAs($this->admin);

    $record = SuggestionGroups::query()->firstOrFail();

    Livewire::test(ListSchoolSuggestions::class)
        ->callTableAction('approve', $record, data: ['name' => 'مدرسة الوكرة', 'stages' => ['preparatory']])
        ->assertHasNoTableActionErrors();

    $school = School::query()->where('country', 'ZZ')->sole();

    foreach ($students as $student) {
        expect(reviewSchoolOf($student))->toBe((int) $school->getKey());
    }

    expect(reviewNotified())->toBe(reviewIds($students));
});

it('links a student who still holds an old school when their suggestion is approved', function (): void {
    $old = School::factory()->withStages('preparatory')->create();
    $student = reviewStudent((int) $old->getKey());

    /*
    | Written by the factory, NOT `SuggestSchool`, on purpose: `SuggestSchool`
    | clears the old school, which would hide a link that asks
    | `school_id IS NULL`. Here the old school is still on the profile, and the
    | link must overwrite it — «pending in this group» is the whole predicate.
    */
    SchoolSuggestion::factory()->create(['student_user_id' => $student->getKey(), 'name' => 'الريان الجديدة']);

    $school = app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds('الريان الجديده'), 'الريان الجديدة', ['preparatory']);

    expect(reviewSchoolOf($student))->toBe((int) $school->getKey())
        ->and(reviewNotified())->toBe([(int) $student->getKey()]);
});

it('refuses an approval whose stages leave out the group\'s stage', function (): void {
    reviewThreeWakra();

    expect(fn () => app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds(), 'الوكرة', ['secondary']))
        ->toThrow(DomainException::class);

    expect(School::query()->where('country', 'ZZ')->count())->toBe(0)
        ->and(SchoolSuggestion::query()->where('status', SuggestionStatus::Pending->value)->count())->toBe(3)
        ->and(reviewNotified())->toBe([]);
});

it('refuses an approval that duplicates a listed school\'s normalised name, hidden ones included', function (): void {
    $students = reviewThreeWakra();
    School::factory()->hidden()->withStages('primary')->create(['name' => 'الوكره']);

    expect(fn () => app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds(), 'مدرسة الوكرة الإعدادية', ['preparatory']))
        ->toThrow(DomainException::class);

    expect(School::query()->where('country', 'ZZ')->count())->toBe(1)
        ->and(SchoolSuggestion::query()->where('status', SuggestionStatus::Pending->value)->count())->toBe(3)
        ->and(reviewSchoolOf($students[0]))->toBeNull();
});

// ─── Merge ──────────────────────────────────────────────────────────────────

it('merges a group into a listed school and creates none', function (): void {
    $osama = School::factory()->withStages('preparatory')->create(['name' => 'أسامة بن زيد']);
    $student = reviewStudent();
    reviewSuggest($student, 'مدرسة أسامه بن زيد الاعدادية');

    $before = School::query()->count();

    app(MergeSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds('اسامه بن زيد'), (string) $osama->uuid);

    expect(School::query()->count())->toBe($before)
        ->and(reviewSchoolOf($student))->toBe((int) $osama->getKey())
        ->and(SchoolSuggestion::query()->sole()->status)->toBe(SuggestionStatus::Merged)
        ->and(SchoolSuggestion::query()->sole()->school_id)->toBe((int) $osama->getKey())
        ->and(reviewNotified())->toBe([(int) $student->getKey()]);
});

it('merges into a school of another stage and gives it the students\' stage (owner decision 2026-12-15)', function (): void {
    // «الوكرة» serves primary only; preparatory students suggest it by name.
    $wakra = School::factory()->withStages('primary')->create(['name' => 'الوكرة']);
    $student = reviewStudent();
    reviewSuggest($student, 'الوكرة');

    app(MergeSchoolSuggestion::class)->handle($this->admin, reviewGroupIds(), (string) $wakra->uuid);

    expect(reviewSchoolOf($student))->toBe((int) $wakra->getKey())
        ->and($wakra->stages()->pluck('grade_levels.slug')->sort()->values()->all())->toBe(['preparatory', 'primary'])
        ->and(SchoolSuggestion::query()->sole()->status)->toBe(SuggestionStatus::Merged);
});

it('refuses a merge into a hidden school or one of another country', function (): void {
    $hidden = School::factory()->withStages('preparatory')->create(['is_active' => false]);
    $abroad = School::factory()->withStages('preparatory')->create(['country' => 'YY']);
    $student = reviewStudent();
    reviewSuggest($student, 'الوكرة');

    foreach ([$hidden, $abroad] as $target) {
        expect(fn () => app(MergeSchoolSuggestion::class)
            ->handle($this->admin, reviewGroupIds(), (string) $target->uuid))
            ->toThrow(DomainException::class);
    }

    expect(reviewSchoolOf($student))->toBeNull()
        ->and(SchoolSuggestion::query()->sole()->status)->toBe(SuggestionStatus::Pending);
});

// ─── Reject ─────────────────────────────────────────────────────────────────

it('rejects a group: nobody linked, the prompt comes back, and each student is told', function (): void {
    $students = reviewThreeWakra();

    app(RejectSchoolSuggestion::class)->handle($this->admin, reviewGroupIds(), 'ليس اسم مدرسة');

    foreach ($students as $student) {
        expect(reviewSchoolOf($student))->toBeNull()
            // «تحت المراجعة» is gone, so «اختر مدرستك» is back (US3-4).
            ->and(app(SchoolDirectory::class)->pendingSuggestion((int) $student->getKey()))->toBeNull();
    }

    $rows = SchoolSuggestion::query()->get();

    expect($rows->pluck('status')->unique()->all())->toBe([SuggestionStatus::Rejected])
        ->and($rows->pluck('reason')->unique()->all())->toBe(['ليس اسم مدرسة'])
        ->and($rows->pluck('school_id')->unique()->all())->toBe([null])
        ->and(reviewNotified())->toBe(reviewIds($students));

    // The reviewer's reason is the record's, never the student's message.
    $bodies = DB::table('notifications')->where('type', NotificationType::SchoolSuggestionDecided->value)->pluck('body');

    foreach ($bodies as $body) {
        expect(json_decode((string) $body, true)['ar'])->not->toContain('ليس اسم مدرسة');
    }
});

// ─── Who the decision reaches ───────────────────────────────────────────────

it('drops a student who picked a listed school out of the group, and leaves their pick standing', function (): void {
    [$a, $b, $c] = reviewThreeWakra();
    $listed = School::factory()->withStages('preparatory')->create();

    /*
    | What picking a listed school does (US3-6, the settings door of T047):
    | the pending suggestion goes and the school is stored. Written here
    | directly because that door belongs to US4.
    */
    $staleIds = reviewGroupIds();
    SchoolSuggestion::query()->where('pending_student_user_id', $c->getKey())->delete();
    DB::table('student_profiles')->where('user_id', $c->getKey())->update(['school_id' => $listed->getKey()]);

    expect((int) SuggestionGroups::query()->sole()->getAttribute('students_count'))->toBe(2);

    // The screen's ids from before the pick no longer describe the group: refused.
    expect(fn () => app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, $staleIds, 'الوكرة', ['preparatory']))
        ->toThrow(DomainException::class);

    expect(School::query()->where('country', 'ZZ')->whereKeyNot($listed->getKey())->count())->toBe(0);

    $school = app(ApproveSchoolSuggestion::class)
        ->handle($this->admin, reviewGroupIds(), 'الوكرة', ['preparatory']);

    expect(reviewSchoolOf($a))->toBe((int) $school->getKey())
        ->and(reviewSchoolOf($b))->toBe((int) $school->getKey())
        ->and(reviewSchoolOf($c))->toBe((int) $listed->getKey())
        ->and(reviewNotified())->toBe(reviewIds([$a, $b]));
});

it('refuses a second decision on the claim\'s affected count, not on a read', function (): void {
    $students = reviewThreeWakra();
    $other = School::factory()->withStages('preparatory')->create();

    // The ids the screen read ONCE, before either decision — the shape of two
    // reviewers who opened the page together.
    $ids = reviewGroupIds();

    $school = app(ApproveSchoolSuggestion::class)->handle($this->admin, $ids, 'الوكرة', ['preparatory']);

    /*
    | Neither later call reads a status first: they reach the link (which finds
    | no pending row) and the conditional UPDATE, which updates zero rows of
    | three — and that count is the only thing that refuses them. A build with
    | no claim would let the merge re-decide the group and the reject overwrite
    | the approval.
    */
    expect(fn () => app(MergeSchoolSuggestion::class)->handle($this->admin, $ids, (string) $other->uuid))
        ->toThrow(DomainException::class);
    expect(fn () => app(RejectSchoolSuggestion::class)->handle($this->admin, $ids, null))
        ->toThrow(DomainException::class);

    $rows = SchoolSuggestion::query()->get();

    expect($rows->pluck('status')->unique()->all())->toBe([SuggestionStatus::Approved])
        ->and($rows->pluck('school_id')->unique()->all())->toBe([(int) $school->getKey()])
        // One notification per student, from the one decision that happened.
        ->and(reviewNotified())->toBe(reviewIds($students));

    foreach ($students as $student) {
        expect(reviewSchoolOf($student))->toBe((int) $school->getKey());
    }
});

it('sends one notification per outcome, pointing at the shelf', function (): void {
    $approved = reviewStudent();
    $merged = reviewStudent();
    $rejected = reviewStudent();
    $listed = School::factory()->withStages('preparatory')->create(['name' => 'الفجر']);

    reviewSuggest($approved, 'النور');
    reviewSuggest($merged, 'مدرسة الفجر');
    reviewSuggest($rejected, 'لا أعرف');

    app(ApproveSchoolSuggestion::class)->handle($this->admin, reviewGroupIds('النور'), 'النور', ['preparatory']);
    app(MergeSchoolSuggestion::class)->handle($this->admin, reviewGroupIds('الفجر'), (string) $listed->uuid);
    app(RejectSchoolSuggestion::class)->handle($this->admin, reviewGroupIds('لا اعرف'), null);

    $rows = DB::table('notifications')
        ->where('type', NotificationType::SchoolSuggestionDecided->value)
        ->get()
        ->keyBy('recipient_user_id');

    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('action_url')->unique()->all())->toBe(['/books'])
        ->and(json_decode((string) $rows[$approved->getKey()]->body, true)['ar'])->toContain('النور')
        ->and(json_decode((string) $rows[$merged->getKey()]->body, true)['ar'])->toContain('الفجر');

    // Three different sentences — one per outcome.
    expect($rows->pluck('body')->unique())->toHaveCount(3);
});

// ─── The door ───────────────────────────────────────────────────────────────

it('refuses the finance officer who owns a workspace — the screen, its count, and every decision', function (): void {
    reviewThreeWakra();
    $listed = School::factory()->withStages('preparatory')->create();
    $ids = reviewGroupIds();

    $officer = $this->confirmTwoFactor(makePlatformStaff(Roles::FINANCE_ADMIN, $this->homeOwner));
    $this->actingAs($officer);
    app()->forgetInstance(WorkspaceContext::class);
    $this->setCurrentWorkspace($this->home, $officer);

    expect(SchoolSuggestionResource::canViewAny())->toBeFalse()
        ->and(SchoolSuggestionResource::decisionQueueVisible())->toBeFalse()
        ->and(SchoolSuggestionResource::getNavigationBadge())->toBeNull()
        // What every button's `->authorize('update')` asks.
        ->and(Gate::forUser($officer)->allows('update', SchoolSuggestion::query()->firstOrFail()))->toBeFalse();

    $this->get(ListSchoolSuggestions::getUrl())->assertForbidden();

    // The Actions ask again: the panel is one door of several.
    expect(fn () => app(ApproveSchoolSuggestion::class)->handle($officer, $ids, 'الوكرة', ['preparatory']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(MergeSchoolSuggestion::class)->handle($officer, $ids, (string) $listed->uuid))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(RejectSchoolSuggestion::class)->handle($officer, $ids, null))
        ->toThrow(AuthorizationException::class);

    expect(SchoolSuggestion::query()->where('status', SuggestionStatus::Pending->value)->count())->toBe(3)
        ->and(reviewNotified())->toBe([]);
});
