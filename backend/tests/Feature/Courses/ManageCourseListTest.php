<?php

declare(strict_types=1);

use App\Modules\Courses\Models\Course;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Modules\Learning\Models\Cohort;
use App\Modules\LiveSessions\Enums\ClassSessionStatus;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\GradeLevel;
use App\Modules\Marketplace\Models\Subject;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Shared\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Output\RenderedContentInterface;
use Tests\TestCase;

/*
| `/courses` as the management screen reads it: the groups, their times, the
| stage, and an envelope that says how many there are.
|
| ⚠️ THE STAGE HAD NO WRITER AT ALL. `courses.grade_level` has been fillable
| since 006 and named by the settlement-rate key, and no request, form, Action or
| seeder ever assigned it — NULL on 95 of 96 rows on the development database,
| measured 2026-09-09. A filter over it could only ever have offered one option,
| which is why the round-trip below ships with the screen that filters by it.
*/

/** @return array{0: Course, 1: mixed, 2: mixed} */
function manageListCourse(?string $title = null): array
{
    /** @var TestCase $test */
    $test = test();

    // ⚠️ The context CACHES its resolution, and the budget case below builds two
    // fixtures in one test — without this the second one's owner is read against
    // the first one's workspace and every request answers 403.
    app()->forgetInstance(WorkspaceContext::class);

    [$workspace, $owner] = $test->createWorkspaceWithOwner();

    $course = app(WorkspaceContext::class)->forWorkspace($workspace, fn (): Course => Course::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'created_by' => $owner->getKey(),
        'title' => $title ?? 'كورس',
    ]));

    return [$course, $workspace, $owner];
}

it('sends each course its groups and the times they meet', function (): void {
    [$course, $workspace, $owner] = manageListCourse();

    $cohort = Cohort::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'course_id' => $course->getKey(),
        'name' => 'المجموعة الأولى',
    ]);

    ClassSession::factory()->create([
        'workspace_id' => $workspace->getKey(),
        // The factory's own default builds a profile with no workspace on it,
        // which the column refuses.
        'teacher_profile_id' => TeacherProfile::factory()->create(['workspace_id' => $workspace->getKey()])->getKey(),
        'course_id' => $course->getKey(),
        'cohort_id' => $cohort->getKey(),
        'status' => ClassSessionStatus::Scheduled->value,
        // A Saturday, so the label is deterministic whatever day the suite runs.
        // بتوقيتِ المنصّةِ ثمّ `->utc()`: اللافتةُ تُكتَبُ بتوقيتِ الطلابِ
        // والتخزينُ UTC، ووقتٌ بلا منطقةٍ هنا يُعلَنُ ثلاثَ ساعاتٍ مبكّراً.
        'starts_at' => now('Asia/Qatar')->next('saturday')->setTime(16, 0)->utc(),
    ]);

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/courses')
        ->assertOk()
        ->assertJsonPath('data.0.cohorts.0.name', 'المجموعة الأولى')
        ->assertJsonPath('data.0.cohorts.0.schedule_preview.0', 'السبت 16:00');
});

it('carries a private one-seat group nowhere near the card', function (): void {
    [$course, $workspace, $owner] = manageListCourse();

    // Born closed with the student's id on it — one named person's own room, not
    // a group anybody chooses between.
    Cohort::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'course_id' => $course->getKey(),
        'name' => 'حصص خاصة',
        'individual_for_user_id' => $owner->getKey(),
    ]);

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/courses')
        ->assertOk()
        ->assertJsonPath('data.0.cohorts', []);
});

/*
| ⚠️ TWO SIZES AND THE FIELD ASSERTED WITH THE COUNT.
| A fixed ceiling on one course passes against an implementation that asks row by
| row; and dropping the bulk stamp produces NO N+1 at all — the key simply goes
| missing, the page gets CHEAPER, and a budget measuring queries alone reports
| the regression as an improvement.
*/
it('costs the same for eight courses as for two, with the groups still on them', function (): void {
    $cost = function (int $courses): int {
        [$first, $workspace, $owner] = manageListCourse();

        app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $owner, $courses): void {
            for ($i = 1; $i < $courses; $i++) {
                Course::factory()->create([
                    'workspace_id' => $workspace->getKey(),
                    'created_by' => $owner->getKey(),
                ]);
            }
        });

        foreach (Course::query()->withoutWorkspaceScope()->where('workspace_id', $workspace->getKey())->get() as $each) {
            Cohort::factory()->create([
                'workspace_id' => $workspace->getKey(),
                'course_id' => $each->getKey(),
            ]);
        }

        Sanctum::actingAs($owner);

        // Warmed twice: the first request pays for settings and permission rows
        // a second one reads from cache, and one warm-up is not steady.
        $this->getJson('/api/v1/courses');
        $this->getJson('/api/v1/courses');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->getJson('/api/v1/courses')->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($response->json('data.0.cohorts'))->toHaveCount(1);

        unset($first);

        return $count;
    };

    expect($cost(8))->toBeLessThanOrEqual($cost(2));
});

it('answers a total, so a page knows there is more than it received', function (): void {
    [, $workspace, $owner] = manageListCourse();

    app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $owner): void {
        Course::factory()->count(2)->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $owner->getKey(),
        ]);
    });

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/courses?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3);
});

// An owner with a co-teacher could not tell whose course was whose (co-teacher
// journey 2026-10-22): each row names who teaches it.
it('names the teacher of each course, co-teachers included', function (): void {
    [$own, $workspace, $owner] = manageListCourse('كورس المالك');
    $coTeacher = $this->addWorkspaceMember($workspace, 'teacher');

    $theirs = app(WorkspaceContext::class)->forWorkspace($workspace, fn (): Course => Course::factory()->create([
        'workspace_id' => $workspace->getKey(),
        'created_by' => $coTeacher->getKey(),
        'title' => 'كورس الشريك',
    ]));

    Sanctum::actingAs($owner);

    $rows = collect($this->getJson('/api/v1/courses')->assertOk()->json('data'))->keyBy('uuid');

    expect($rows[$own->uuid]['teacher_name'])->toBe($owner->name)
        ->and($rows[$theirs->uuid]['teacher_name'])->toBe($coTeacher->name);
});

it('stores and updates the stage, and refuses one that is not a stage', function (): void {
    [$course, , $owner] = manageListCourse();

    GradeLevel::query()->firstOrCreate(['slug' => 'secondary'], ['name' => 'الثانوية', 'is_active' => true]);
    $subject = Subject::factory()->create(['name' => 'الرياضيات']);

    Sanctum::actingAs($owner);

    $created = $this->postJson('/api/v1/courses', [
        'title' => 'فيزياء',
        'subject' => $subject->uuid,
        'grade_level' => 'secondary',
        'course_type' => Course::TYPE_RECORDED,
    ])->assertCreated();

    expect($created->json('grade_level'))->toBe('secondary');

    $this->putJson("/api/v1/courses/{$course->uuid}", ['grade_level' => 'secondary'])
        ->assertOk()
        ->assertJsonPath('grade_level', 'secondary');

    $this->putJson("/api/v1/courses/{$course->uuid}", ['grade_level' => 'year-10'])
        ->assertStatus(422);
});

/*
| ⚠️ EACH ROW IS RENDERED ONCE. The index used to resolve the whole page through
| `CourseResource::collection()`, throw its `data` away, and resolve every row a
| second time with the groups and the teacher's name stamped in — so every
| description went through CommonMark twice. No query is involved, so a budget
| test cannot see it; the converter is counted instead. A list row carries the
| plain-text excerpt the card reads, not the source and its render.
*/
it('renders each course description once on the management list', function (): void {
    [$course, $workspace, $owner] = manageListCourse();

    app(WorkspaceContext::class)->forWorkspace($workspace, function () use ($workspace, $owner, $course): void {
        $course->forceFill(['description' => '*وصف* الكورس'])->save();

        Course::factory()->count(2)->create([
            'workspace_id' => $workspace->getKey(),
            'created_by' => $owner->getKey(),
            'description' => '*وصف آخر*',
        ]);
    });

    $converted = 0;

    $counting = new class(new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]), $converted) extends MarkdownConverter
    {
        public function __construct(EnvironmentInterface $environment, private int &$counter)
        {
            $environment->addExtension(new CommonMarkCoreExtension);
            parent::__construct($environment);
        }

        public function convert(string $input): RenderedContentInterface
        {
            $this->counter++;

            return parent::convert($input);
        }
    };

    $slot = new ReflectionProperty(MarkdownRenderer::class, 'converter');
    $previous = $slot->getValue();
    $slot->setValue(null, $counting);

    try {
        Sanctum::actingAs($owner);

        $response = $this->getJson('/api/v1/courses')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonStructure(['data', 'links', 'meta']);
    } finally {
        $slot->setValue(null, $previous);
    }

    expect($converted)->toBe(3);

    // The stamps still reach the one render.
    foreach ($response->json('data') as $row) {
        expect($row['teacher_name'])->toBe($owner->name)
            ->and($row['cohorts'])->toBe([])
            ->and($row)->not->toHaveKey('description')
            ->and($row)->not->toHaveKey('description_html')
            ->and($row['description_excerpt'])->toBeIn(['وصف الكورس', 'وصف آخر']);
    }

    // The single read keeps the source and its render, for the edit form.
    $this->getJson("/api/v1/courses/{$course->uuid}")
        ->assertOk()
        ->assertJsonPath('description', '*وصف* الكورس')
        ->assertJsonPath('description_html', "<p><em>وصف</em> الكورس</p>\n")
        ->assertJsonMissingPath('description_excerpt');
});
