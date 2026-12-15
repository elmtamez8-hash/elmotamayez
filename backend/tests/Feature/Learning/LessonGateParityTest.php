<?php

declare(strict_types=1);

use App\Modules\Courses\Enums\ContentStatus;
use App\Modules\Courses\Models\Chapter;
use App\Modules\Courses\Models\Lesson;
use App\Modules\Courses\Models\LessonCohortScope;
use App\Modules\Learning\Models\Cohort;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Learning\Support\LessonAccess;
use App\Modules\Learning\Support\LessonGate;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Marketplace\Models\TeacherProfile;
use Illuminate\Support\Str;
use Tests\Support\CurriculumFixtures;

uses(CurriculumFixtures::class);

/*
| ⚠️ THE ONLY GUARD AGAINST TWO ANSWERS TO ONE QUESTION.
|
| `LessonGate::for()` decides whether one item opens; `forTree()` decides it for
| two hundred at once, because a curriculum screen cannot ask per row. The
| tempting shape — a bulk computation written BESIDE the single-row one — is the
| defect this repository has paid for in `BookingEligibility` (a host told they
| were not enrolled with themselves), in `ListLeaderboardScopes` (boards offered
| that the API refused), and most sharply in the recording `IssuePlaybackGrant`
| allowed while `accessTo()` refused, which made a paid-for lesson unreachable.
|
| So this file asserts the two agree on `allowed` AND on `code`, for every item
| of a tree that reaches all six refusals. Nothing else can see the drift: each
| form's own tests are individually correct while they disagree.
|
| ⚠️ AND IT ASSERTS THE SIX ARE PRESENT. A parity test over a fixture that only
| exercises the sequence path passes on a bulk form with no exam branch, no seat
| branch and no visibility branch in it at all — the same "green because of the
| wrong condition" shape spec 013's US6 shipped nine times.
*/

/**
 * @param  array<string, Lesson>  $lessons
 * @return array<string, string> key → the code `for()` answered with, or 'allowed'
 */
function parityCodes(Enrollment $enrollment, array $lessons): array
{
    $single = [];
    $bulk = LessonGate::forTree($enrollment);

    foreach ($lessons as $key => $lesson) {
        $one = LessonGate::for($enrollment, $lesson->fresh());
        $many = $bulk[(int) $lesson->getKey()] ?? null;

        expect($many)->not->toBeNull("forTree() answered nothing for «{$lesson->title}»");
        expect($many->allowed)->toBe($one->allowed, "«{$lesson->title}»: forTree() says ".var_export($many->allowed, true).' and for() says '.var_export($one->allowed, true));
        expect($many->code)->toBe($one->code, "«{$lesson->title}»: forTree() code «{$many->code}» ≠ for() code «{$one->code}»");
        expect($many->message)->toBe($one->message, "«{$lesson->title}»: the two forms word the same refusal differently");
        expect($many->blockedByTitle)->toBe($one->blockedByTitle);

        $single[$key] = $one->allowed ? 'allowed' : (string) $one->code;
    }

    return $single;
}

it('answers every item of a tree exactly as the single-item gate does', function (): void {
    ['enrollment' => $enrollment, 'lessons' => $lessons] = $this->curriculumTree();

    $codes = parityCodes($enrollment, $lessons);

    // ⚠️ The parity assertions above are vacuous over a fixture that never
    // reaches a branch. This is what makes them bite.
    expect($codes)->toBe([
        'done' => 'allowed',
        'exam_ok' => 'allowed',
        'open' => 'allowed',
        'sequence' => LessonAccess::SEQUENCE,
        'draft' => LessonAccess::NOT_VISIBLE,
        'archived' => LessonAccess::NOT_VISIBLE,
        'preview' => 'allowed',
        'no_seat' => LessonAccess::NO_SEAT,
        'exam_failed' => LessonAccess::SEQUENCE,
        'exam_pass' => LessonAccess::EXAM_PASS,
        'exam_untouched' => LessonAccess::SEQUENCE,
        'exam_attempt' => LessonAccess::EXAM_ATTEMPT,
    ]);
});

/*
| ⚠️ THE ORDER OF THE FIRST FOUR CONDITIONS IS SEMANTICS, NOT STYLE.
|
| `is_preview` is asked AFTER the visibility chain and BEFORE the enrolment
| status. A bulk form that hoisted the status check — the natural thing to do,
| since it is one boolean for the whole tree — would close the preview items of
| every expired enrolment, which is the one thing a preview exists to keep open.
*/
it('keeps preview open on an inactive enrolment, and closes everything else', function (): void {
    ['enrollment' => $enrollment, 'lessons' => $lessons] = $this->curriculumTree();

    $enrollment->update(['status' => 'expired']);
    $enrollment->refresh();

    $codes = parityCodes($enrollment, $lessons);

    expect($codes['preview'])->toBe('allowed')
        ->and($codes['draft'])->toBe(LessonAccess::NOT_VISIBLE)
        ->and($codes['archived'])->toBe(LessonAccess::NOT_VISIBLE)
        ->and($codes['done'])->toBe(LessonAccess::INACTIVE)
        ->and($codes['open'])->toBe(LessonAccess::INACTIVE)
        ->and($codes['no_seat'])->toBe(LessonAccess::INACTIVE);
});

/*
| A course with no sequence at all: every published item opens, and the recording
| still does not — the seat is a different question from the order.
*/
it('agrees on a non-sequential course, where only the seat still refuses', function (): void {
    ['enrollment' => $enrollment, 'lessons' => $lessons] = $this->curriculumTree();

    $enrollment->course->update(['is_sequential' => false]);
    $enrollment->load('course');

    $codes = parityCodes($enrollment, $lessons);

    expect($codes['sequence'])->toBe('allowed')
        ->and($codes['exam_pass'])->toBe('allowed')
        ->and($codes['exam_attempt'])->toBe('allowed')
        ->and($codes['draft'])->toBe(LessonAccess::NOT_VISIBLE)
        ->and($codes['archived'])->toBe(LessonAccess::NOT_VISIBLE)
        ->and($codes['no_seat'])->toBe(LessonAccess::NO_SEAT);
});

/*
| ⛔ `is_free` IS THE SAME QUESTION AS `is_preview`, AND THE GATE READ ONLY ONE
| HALF OF IT UNTIL 2026-09-09.
|
| Spec 032's third open decision. `Lesson::isOpen()` is `is_preview || is_free`
| and `isPubliclyReadable()` is built on it, so an `is_free` embedded lesson was
| offered to a STRANGER off the public course page while this gate — the only
| surface in the product that plays a lesson — refused it to the enrolled student
| whose term had lapsed. Two doors, disagreeing, and the video opening only from
| the one that was never meant to carry it. That is spec 018's recording defect
| reached from a new direction.
|
| ⚠️ THE INACTIVE ENROLMENT IS THE LOAD-BEARING HALF OF THIS CASE. On an ACTIVE
| enrolment a non-sequential free item opens anyway, so a test written that way
| passes against a gate with no `is_free` in it at all — green over exactly the
| bug. The refusal has to be the one `isOpen()` is meant to jump.
*/
it('opens an is_free item on an inactive enrolment, in BOTH forms', function (): void {
    ['enrollment' => $enrollment, 'lessons' => $lessons] = $this->curriculumTree();

    // Marked free rather than preview — the half that was not being read.
    $lessons['sequence']->update(['is_free' => true, 'is_preview' => false]);

    $enrollment->update(['status' => 'expired']);
    $enrollment->refresh();

    $codes = parityCodes($enrollment, $lessons);

    expect($codes['sequence'])->toBe('allowed')
        // ⚠️ And the control: everything NOT open still shuts on the same
        // enrolment, or «allowed» above would just be a gate that stopped
        // refusing anything.
        ->and($codes['done'])->toBe(LessonAccess::INACTIVE)
        ->and($codes['open'])->toBe(LessonAccess::INACTIVE)
        ->and($codes['draft'])->toBe(LessonAccess::NOT_VISIBLE);
});

/*
| ⛔ ٠٢٦ — الرمزانِ الجديدانِ يدخلانِ تجهيزةَ المقارنة.
|
| بلا هذه الحالةِ يبقى `LessonGateParityTest` أخضرَ على بناءٍ كُتِبَ فيه الفرعُ
| في `for()` وحدَها أو في `forTree()` وحدَها — وهو «بابانِ يختلفان» يعودُ من
| البابِ الذي وُضِعَ هذا الملفُّ لإغلاقِه.
|
| **كيفَ يمسك**: احذفِ السؤالَ من `forTree()` وحدَه ⇒ تسقطُ هذه الحالةُ برمزٍ
| مختلفٍ بينَ الصيغتَين.
*/
it('agrees on a narrowed item and on one waiting for its session', function (): void {
    ['enrollment' => $enrollment, 'lessons' => $lessons] = $this->curriculumTree();

    $scoped = $lessons['open'];
    $waiting = $lessons['sequence'];

    $cohort = Cohort::factory()->create([
        'workspace_id' => $enrollment->workspace_id,
        'course_id' => $enrollment->course_id,
        'created_by' => $enrollment->course->created_by,
    ]);

    LessonCohortScope::query()->create([
        'workspace_id' => $enrollment->workspace_id,
        'lesson_id' => $scoped->getKey(),
        'cohort_id' => $cohort->getKey(),
    ]);

    // حصّةٌ مجدولةٌ لم تُعقَدْ بعد — والعمودُ ليس في `$fillable` عن قصد.
    $session = ClassSession::factory()->create([
        'workspace_id' => $enrollment->workspace_id,
        'teacher_profile_id' => TeacherProfile::factory()->create([
            'workspace_id' => $enrollment->workspace_id,
        ])->getKey(),
        'course_id' => $enrollment->course_id,
    ]);

    $waiting->forceFill(['release_session_id' => $session->getKey()])->save();

    $codes = parityCodes($enrollment->fresh(), $lessons);

    expect($codes['open'])->toBe(LessonAccess::OUT_OF_SCOPE)
        ->and($codes['sequence'])->toBe(LessonAccess::UNRELEASED);
});

/*
| ⛔ TWO CHAPTERS, BECAUSE `lessons.order` IS UNIQUE ONLY INSIDE ONE.
|
| `Course::lessons()` sorts by a bare `order`, and `orderedLessons()` used to keep
| that sort in FRONT of the section and chapter orders — so the walk read
| «A1, B1, A2, B2» instead of «A1, A2, B1, B2». `forTree()` carries the last
| eligible item it passed, so it judged A2 against B1 while `for()` judged it
| against A1. Every fixture above has one chapter, where the two orders are the
| same order, and that is why none of them could see it.
|
| **How it catches**: drop `reorder()` from `orderedLessons()` ⇒ `forTree()`
| answers A2 `sequence` (behind an unfinished B1) and `for()` answers `allowed`.
*/
it('walks a sequential course chapter by chapter, not lesson number by lesson number', function (): void {
    ['enrollment' => $enrollment, 'course' => $course, 'section' => $section, 'chapter' => $first, 'lessons' => $tree] = $this->curriculumTree();

    $wid = $enrollment->workspace_id;

    // Clear the fixture's lessons away so the two chapters are the whole tree.
    Lesson::query()->withoutWorkspaceScope()->whereIn('id', array_map(fn (Lesson $l): int => (int) $l->getKey(), $tree))->delete();

    $second = Chapter::create([
        'workspace_id' => $wid, 'section_id' => $section->getKey(), 'course_id' => $course->getKey(),
        'title' => 'الفصل الثاني', 'status' => ContentStatus::Published, 'order' => 2,
    ]);

    $make = fn (Chapter $chapter, int $order, string $title): Lesson => Lesson::create([
        'workspace_id' => $wid, 'course_id' => $course->getKey(),
        'section_id' => $section->getKey(), 'chapter_id' => $chapter->getKey(),
        'uuid' => Str::uuid(), 'title' => $title, 'type' => 'article',
        'status' => ContentStatus::Published, 'order' => $order, 'content' => 'نصّ',
    ]);

    $lessons = [
        'a1' => $make($first, 1, 'أ١'),
        'a2' => $make($first, 2, 'أ٢'),
        'b1' => $make($second, 1, 'ب١'),
        'b2' => $make($second, 2, 'ب٢'),
    ];

    foreach (['a1', 'a2'] as $finished) {
        $enrollment->progress()->create([
            'workspace_id' => $wid,
            'lesson_id' => $lessons[$finished]->getKey(),
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }

    expect($enrollment->fresh()->orderedLessons()->pluck('title')->all())->toBe(['أ١', 'أ٢', 'ب١', 'ب٢']);

    $codes = parityCodes($enrollment->fresh(), $lessons);

    expect($codes)->toBe([
        'a1' => 'allowed',
        'a2' => 'allowed',
        'b1' => 'allowed',
        'b2' => LessonAccess::SEQUENCE,
    ]);
});
