<?php

declare(strict_types=1);

use App\Modules\Learning\Http\Controllers\CohortController;
use App\Modules\Learning\Http\Controllers\EnrollmentController;
use App\Modules\Learning\Http\Controllers\ManageCohortController;
use Illuminate\Support\Facades\Route;

/*
| A teacher's join link, opened by a student who may have no account yet: it
| names the course and nothing else. An unknown, renewed or switched-off link and
| a course that cannot be joined all answer the same 404.
*/
Route::get('/course-invites/{token}', [EnrollmentController::class, 'invite'])->middleware('throttle:public');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/course-invites/{token}/join', [EnrollmentController::class, 'join'])->middleware('throttle:cohort-write');
    Route::get('/enrollments', [EnrollmentController::class, 'index']);
    Route::post('/courses/{courseUuid}/enroll', [EnrollmentController::class, 'enroll']);
    // The course as a curriculum — the tree with a state and a reason on every
    // row. Addressed by COURSE uuid, because that is what the page reaching it
    // holds; the enrolment is found from the viewer, and finding it is the guard.
    Route::get('/courses/{courseUuid}/curriculum', [EnrollmentController::class, 'curriculum']);

    // What was said about this course, for the student it was said to (FR-019).
    // The teacher's `/manage/announcements` is a different list answering a
    // different question — it carries who was reached and who has read, which is
    // the publisher's business and a headcount of the class.
    Route::get('/courses/{courseUuid}/announcements', [EnrollmentController::class, 'announcements']);

    Route::get('/enrollments/{enrollmentUuid}/lessons/{lessonUuid}', [EnrollmentController::class, 'showLesson']);

    // The same item, resolved from the viewer's own enrolment. `/learn/{lesson}`
    // is reached from a page that knows the course uuid, not the enrolment's.
    Route::get('/learn/lessons/{lessonUuid}', [EnrollmentController::class, 'showLessonForViewer']);
    Route::post('/enrollments/{enrollmentUuid}/lessons/{lessonUuid}/complete', [EnrollmentController::class, 'completeLesson']);
    /*
    | التراجعُ عن الإتمام — درسٌ واحدٌ أو الكورسُ كلُّه.
    |
    | ⚠️ والشهادةُ خارجَ هذا البابِ تماماً: الإجراءُ لا يلمسُ جدولَها، وفهرسُها
    | الفريدُ يمنعُ صفّاً ثانياً عندَ الإتمامِ من جديد. فالتراجعُ يُرجِعُ التقدّمَ
    | ولا يسحبُ ما كُسِبَ مرّةً.
    */
    Route::post('/enrollments/{enrollmentUuid}/lessons/{lessonUuid}/reset', [EnrollmentController::class, 'resetLesson']);
    Route::post('/enrollments/{enrollmentUuid}/reset', [EnrollmentController::class, 'resetCourse']);

    /*
    | ── المجموعات · الطالب ─────────────────────────────────────────────────
    |
    | ⚠️ EVERY WRITE IS BEHIND THE NAMED LIMITER `cohort-write`. An inline
    | `throttle:N,M` is banned in this tree: `ThrottleRequests` keys guests on
    | `domain|ip` with NO route in the hash, so every inline limit shares one
    | counter and the strictest one in the application wins — browsing the
    | marketplace used to lock a visitor out of logging in.
    */
    Route::get('/courses/{courseUuid}/cohorts', [CohortController::class, 'index']);

    // Who is in it (FR-050). Read-only, so outside the write limiter — and
    // guarded on an OPEN membership, unlike the group's thread one tab away,
    // which FR-046 keeps readable for whoever was ever in it.
    Route::get('/cohorts/{cohortUuid}/roster', [CohortController::class, 'roster']);

    Route::middleware('throttle:cohort-write')->group(function (): void {
        Route::post('/cohorts/{cohortUuid}/join', [CohortController::class, 'join']);
        /*
        | ٠٣٤ · FR-026 — دَورُ الكورسِ المكتمل، خلفَ الحدِّ المُسمّى نفسِه.
        |
        | ⚠️ والحدُّ السطريُّ (`throttle:5,1`) ممنوعٌ في هذه الشجرة:
        | `ThrottleRequests` يُفهرِسُ الزائرَ على `domain|ip` بلا مسارٍ في التجزئة،
        | فكلُّ حدٍّ سطريٍّ يتقاسمُ عدّاداً واحداً ويفوزُ أشدُّها.
        */
        Route::post('/courses/{courseUuid}/waitlist', [CohortController::class, 'joinWaitlist']);
        Route::post('/cohorts/{cohortUuid}/transfer-requests', [CohortController::class, 'requestTransfer']);
        Route::delete('/transfer-requests/{transferRequestUuid}', [CohortController::class, 'withdraw']);
    });

    /*
    | ── المجموعات · المدرّس ────────────────────────────────────────────────
    |
    | ⚠️ THERE IS NO `DELETE /manage/cohorts/{cohort}`, and its absence is the
    | requirement (FR-035). Archiving keeps the closed memberships pointing at
    | something that resolves and keeps the history readable; a delete would turn
    | every one of them into a row naming a group that no longer exists.
    */
    Route::get('/manage/courses/{course}/cohorts', [ManageCohortController::class, 'index']);
    // The group's own page: everything about one run, reached by its uuid alone.
    Route::get('/manage/cohorts/{cohort}', [ManageCohortController::class, 'show']);
    Route::get('/manage/cohorts/{cohort}/members', [ManageCohortController::class, 'members']);
    Route::get('/manage/cohorts/{cohort}/eligible-students', [ManageCohortController::class, 'eligibleStudents']);
    Route::get('/manage/cohorts/{cohort}/history', [ManageCohortController::class, 'history']);
    Route::get('/manage/courses/{course}/students/{student}/cohort-history', [ManageCohortController::class, 'studentHistory']);
    Route::get('/manage/courses/{course}/transfer-requests', [ManageCohortController::class, 'transferRequests']);

    Route::middleware('throttle:cohort-write')->group(function (): void {
        Route::post('/manage/courses/{course}/cohorts', [ManageCohortController::class, 'store']);
        Route::patch('/manage/cohorts/{cohort}', [ManageCohortController::class, 'update']);
        Route::post('/manage/cohorts/{cohort}/archive', [ManageCohortController::class, 'archive']);
        Route::post('/manage/cohorts/{cohort}/members', [ManageCohortController::class, 'addMember']);
        Route::delete('/manage/cohorts/{cohort}/members/{user}', [ManageCohortController::class, 'removeMember']);
        Route::post('/manage/transfer-requests/{transferRequest}/approve', [ManageCohortController::class, 'approve']);
        Route::post('/manage/transfer-requests/{transferRequest}/reject', [ManageCohortController::class, 'reject']);
    });
});
