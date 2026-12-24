<?php

declare(strict_types=1);

use App\Modules\Assessments\Http\Controllers\AccommodationController;
use App\Modules\Assessments\Http\Controllers\AdaptiveController;
use App\Modules\Assessments\Http\Controllers\AnalyticsController;
use App\Modules\Assessments\Http\Controllers\AssignmentController;
use App\Modules\Assessments\Http\Controllers\AttemptController;
use App\Modules\Assessments\Http\Controllers\BankController;
use App\Modules\Assessments\Http\Controllers\ConceptController;
use App\Modules\Assessments\Http\Controllers\ExamController;
use App\Modules\Assessments\Http\Controllers\ExamItemsController;
use App\Modules\Assessments\Http\Controllers\GradingController;
use App\Modules\Assessments\Http\Controllers\ImportController;
use App\Modules\Assessments\Http\Controllers\MistakeController;
use App\Modules\Assessments\Http\Controllers\PracticeController;
use App\Modules\Assessments\Http\Controllers\StaffAttemptController;
use App\Modules\Assessments\Http\Controllers\StudyRoomController;
use App\Modules\Assessments\Http\Controllers\SubmissionFileController;
use App\Modules\Assessments\Http\Controllers\UnlockRuleController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    // Exam management.
    Route::get('/exams', [ExamController::class, 'index']);
    Route::post('/exams', [ExamController::class, 'store']);
    Route::get('/exams/{examUuid}', [ExamController::class, 'show']);
    Route::put('/exams/{exam}', [ExamController::class, 'update']);
    Route::post('/exams/{exam}/publish', [ExamController::class, 'publish']);
    Route::delete('/exams/{exam}', [ExamController::class, 'destroy']);

    /*
     | ⚠️ THE FOUR NESTED QUESTION ROUTES WERE REMOVED IN SPEC 008, AND REMOVING
     | THEM IS A SECURITY FIX RATHER THAN A CLEANUP.
     |
     | They wrote to the same `questions` table the bank now owns, guarded by
     | `questions.manage` alone — so they were a back door past every rule the
     | bank screen enforces. `DELETE` called `$question->delete()`, a PERMANENT
     | delete of a question with recorded attempts, which FR-005 forbids in favour
     | of disabling. `POST` created a question with no concept, no Bloom level and
     | no content hash, which FR-002 forbids outright.
     |
     | And their only ownership guard was `$question->exam_id !== $exam->id` — a
     | comparison against the column step 6 of the migration chain drops. They
     | would not merely have stayed wrong; they would have stopped working while
     | still accepting requests.
     |
     | Their replacement is `/manage/bank/questions` plus `/manage/exams/{uuid}/items`.
     */

    /*
     | The question bank (spec 008).
     |
     | Reads are `bank.view`, writes are `questions.manage`, and the split is
     | enforced in QuestionPolicy rather than here — a permission named in a route
     | file is a permission the importer and the panel do not consult.
     |
     | ⚠️ `throttle:authoring` IS A NAMED LIMITER, and inline `throttle:60,1` is
     | banned across this codebase: ThrottleRequests keys guests on `domain|ip`
     | with no route in the hash, so every inline limit shares one counter and the
     | strictest one wins.
     */
    Route::prefix('manage/bank')->group(function (): void {
        Route::get('/questions', [BankController::class, 'index']);
        Route::get('/questions/{question}', [BankController::class, 'show']);

        Route::middleware('throttle:authoring')->group(function (): void {
            Route::post('/questions', [BankController::class, 'store']);
            Route::put('/questions/placement', [BankController::class, 'place']);
            Route::patch('/questions/{question}', [BankController::class, 'update']);
            Route::delete('/questions/{question}', [BankController::class, 'destroy']);

            Route::post('/concepts', [ConceptController::class, 'store']);
            Route::patch('/concepts/{concept}', [ConceptController::class, 'update']);
        });

        Route::get('/concepts', [ConceptController::class, 'index']);

        // The upload answers 202 and hands back an id; the report is polled at
        // the second route, and the notification is what brings the teacher back
        // to it once they have closed the tab.
        Route::get('/imports', [ImportController::class, 'index']);
        Route::get('/imports/{import}', [ImportController::class, 'show']);
        Route::post('/imports', [ImportController::class, 'store'])
            ->middleware('throttle:upload');
    });

    // Which bank questions an exam includes, and in what order. The complete
    // list every time — see SyncExamItems for why a partial edit cannot work.
    Route::get('/manage/exams/{exam}/items', [ExamItemsController::class, 'index']);
    Route::put('/manage/exams/{exam}/items', [ExamItemsController::class, 'sync'])
        ->middleware('throttle:authoring');

    /*
     | Item analysis (spec 008 · US2). Read-only, and read from the rollup.
     |
     | No named limiter: these are GETs behind `auth:sanctum` that touch two
     | small tables and run no aggregate. The cross-teacher view is the same two
     | routes with `?scope=platform`, gated on a permission no tenant role holds
     | — a separate `/admin` path would be a second reader of the same rows, and
     | the one most likely to be left scoped by accident.
     */
    Route::get('/manage/analytics/questions', [AnalyticsController::class, 'questions']);
    Route::get('/manage/analytics/concepts', [AnalyticsController::class, 'concepts']);

    /*
     | The mistake notebook, and the paper built from it (spec 008 · US3).
     |
     | ⚠️ The GET carries no limiter and the POST carries `throttle:practice`,
     | and the asymmetry is the point: reading is two queries over one student's
     | own rows, while building writes an attempt plus a row per question. The
     | limiter is keyed by USER and not by ip — the callers are students, and
     | students sit in classrooms behind one address, where an ip key lets one
     | bored pupil in the back row lock their whole class out of revising.
     */
    Route::get('/mistakes', [MistakeController::class, 'index']);

    /*
     | What the filter bar may offer — derived from the notebook's own query, so
     | it can never offer an option the notebook answers empty. Four grouped
     | reads over the reader's own rows, loaded once per visit; no limiter, for
     | the same reason the notebook itself carries none.
     */
    Route::get('/mistakes/filters', [MistakeController::class, 'options']);

    Route::post('/practice/from-mistakes', [MistakeController::class, 'practice'])
        ->middleware('throttle:practice');

    /*
     | The self-generated paper (spec 008 · US4), and reading it back marked.
     |
     | The result route carries no limiter and needs none — it is a read of two
     | small tables belonging to one attempt. The generator carries the same
     | user-keyed limiter as the mistake paper: each call writes an attempt plus
     | a row per question.
     */
    /*
    | The pickers, before there is a paper to pick for.
    |
    | No limiter: it is a read scoped to the caller's own enrolments, and the
    | screen asks for it once per visit.
    */
    Route::get('/practice/filters', [PracticeController::class, 'options']);

    Route::post('/practice/exams', [PracticeController::class, 'store'])
        ->middleware('throttle:practice');
    Route::get('/practice/attempts/{attempt}/result', [PracticeController::class, 'result']);

    /*
     | The adaptive path (spec 012 · US1).
     |
     | ⚠️ `{session}` IS A STRING, NOT A BOUND MODEL, and that is the guard rather
     | than a style. `WorkspaceScope` adds no condition when the context is null
     | and it is null for every student — so an implicit binding would resolve any
     | student's session by uuid, and the policy behind it could not save it
     | because a student holds no role in any workspace either. Each Action
     | resolves the uuid itself, with the ownership condition in the same query.
     |
     | ⚠️ AND THE TWO LIMITERS ARE DIFFERENT ON PURPOSE. A named limiter is one
     | bucket per user, so answering — twenty writes in a twenty-question session
     | by design — cannot share `practice`'s ceiling of ten with STARTING one, or
     | the student is cut off in the middle of the tenth question. `throttle:5,1`
     | inline is banned across this codebase for the neighbouring reason.
     */
    Route::get('/practice/adaptive/concepts', [AdaptiveController::class, 'concepts'])
        ->middleware('throttle:practice');

    Route::post('/practice/adaptive', [AdaptiveController::class, 'store'])
        ->middleware('throttle:practice');

    Route::middleware('throttle:adaptive-step')->group(function (): void {
        Route::post('/practice/adaptive/{session}/answer', [AdaptiveController::class, 'answer']);
        Route::post('/practice/adaptive/{session}/end', [AdaptiveController::class, 'end']);
    });

    /*
     | Group study rooms (spec 012 · US3).
     |
     | ⚠️ `{room}` IS A STRING AND NEVER A BOUND MODEL, for the reason written
     | above the adaptive routes: `WorkspaceScope` adds no condition when the
     | context is null and it is null for every student, so an implicit binding
     | resolves any room on the platform — and no policy behind it could save it,
     | because a student holds no role in any workspace either. `StudyRoomAccess`
     | resolves the uuid and answers both questions the module asks of it.
     |
     | ⚠️ AND THE TWO LIMITERS ARE DIFFERENT ON PURPOSE. `study-room-write` is ten
     | a minute because each of those calls costs a broadcast to everybody else in
     | the room — a cost that is not the caller's alone — while ANSWERING is
     | twenty or thirty writes inside one room by design and shares
     | `adaptive-step`'s sixty. Reusing one limiter for both cuts a student off
     | in the middle of the paper. A named limiter is one bucket per user, which
     | is exactly why `throttle:5,1` inline is banned across this codebase.
     */
    Route::middleware('throttle:study-room-write')->group(function (): void {
        Route::post('/study-rooms', [StudyRoomController::class, 'store']);
        Route::get('/study-rooms', [StudyRoomController::class, 'index']);
        Route::post('/study-rooms/{room}/join', [StudyRoomController::class, 'join']);
    });

    Route::middleware('throttle:adaptive-step')->group(function (): void {
        Route::get('/study-rooms/{room}', [StudyRoomController::class, 'show']);
        Route::post('/study-rooms/{room}/answer', [StudyRoomController::class, 'answer']);
        Route::get('/study-rooms/{room}/board', [StudyRoomController::class, 'board']);
    });

    /*
     | The grading board (spec 008 · US5).
     |
     | The three GETs carry no limiter — they are reads behind `grading.perform`
     | with a declared eager-load budget. The writes carry `throttle:authoring`,
     | the same limiter the bank uses: each one appends to an append-only table
     | and may close an attempt out, notify a student and re-issue a result.
     |
     | ⚠️ The rubric hangs off the QUESTION, not off the exam. A mark scheme
     | belongs to the question wherever it is used, which is the whole point of
     | the bank — putting it on the exam would mean writing it again for every
     | paper the question appears in, and the second copy is the one that drifts.
     */
    Route::prefix('manage/grading')->group(function (): void {
        Route::get('/queue', [GradingController::class, 'queue']);
        Route::get('/queue/count', [GradingController::class, 'count']);
        Route::get('/attempts/{attempt}', [GradingController::class, 'show']);

        Route::middleware('throttle:authoring')->group(function (): void {
            Route::post('/answers/{answer}', [GradingController::class, 'grade']);
            Route::patch('/answers/{answer}', [GradingController::class, 'revise']);
            Route::patch('/settings', [GradingController::class, 'updateSettings']);
        });
    });

    Route::put('/manage/bank/questions/{question}/rubric', [GradingController::class, 'saveRubric'])
        ->middleware('throttle:authoring');

    /*
     | Homework (spec 008 · US6).
     |
     | One list endpoint with two branches rather than two routes: the teacher's
     | view legitimately includes drafts, and a second route over the same table
     | is a second place to forget that filter.
     |
     | The hand-in carries `throttle:upload` because it may carry a file; the
     | writes a teacher makes carry `throttle:authoring`, the same limiter the
     | bank and the grading board use. Reads carry none — they are indexed
     | queries behind `auth:sanctum` with their counts in the query.
     */
    // The pickers for the list above, from the list's own predicate.
    Route::get('/assignments/filters', [AssignmentController::class, 'filters']);

    Route::get('/assignments', [AssignmentController::class, 'index']);
    Route::get('/assignments/{assignmentUuid}', [AssignmentController::class, 'show']);
    Route::post('/assignments/{assignmentUuid}/submissions', [AssignmentController::class, 'submit'])
        ->middleware('throttle:upload');

    Route::middleware('throttle:authoring')->group(function (): void {
        Route::post('/manage/assignments', [AssignmentController::class, 'store']);
        Route::patch('/manage/assignments/{assignment}', [AssignmentController::class, 'update']);
        Route::post('/manage/assignments/{assignment}/publish', [AssignmentController::class, 'publish']);
        Route::post('/manage/assignments/{assignment}/extensions', [AssignmentController::class, 'extend']);
        Route::post('/manage/submissions/{submission}/grade', [AssignmentController::class, 'grade']);

        Route::post('/manage/accommodations', [AccommodationController::class, 'store']);
        Route::delete('/manage/accommodations/{accommodation}', [AccommodationController::class, 'destroy']);
    });

    Route::get('/manage/assignments/{assignment}/submissions', [AssignmentController::class, 'submissions']);
    Route::get('/manage/accommodations', [AccommodationController::class, 'index']);

    /*
     | ⚠️ `signed` AND `auth:sanctum` TOGETHER, and neither is redundant. The
     | signature alone has no reader to compare its `reader` parameter against;
     | the session alone makes the url guessable from a uuid. The policy runs
     | again inside the controller, which is the half a signature cannot express:
     | it proves who asked for the link, never whether they may still read
     | (FR-048أ). Five minutes, declared in the controller.
     |
     | Inside the auth group, so it inherits `auth:sanctum` from it — which is
     | why the client FETCHES it with the bearer and never navigates to it.
     | `signed:relative` because the link is minted relative; see `linkFor()`.
     */
    Route::get('/submissions/{submission}/file', SubmissionFileController::class)
        ->middleware('signed:relative')
        ->name('submissions.file');

    /*
     | The unlock condition (spec 008 · US7).
     |
     | Reads and writes are `unlock.rules.manage`, checked in the controller
     | rather than named here — a permission in a route file is a permission the
     | panel and the seeder do not consult. `throttle:authoring` on the writes,
     | the same limiter the bank and the grading board use.
     |
     | The STUDENT's side of this feature has no route here at all: it is
     | `/class-sessions/{uuid}/eligibility`, owned by LiveSessions because that
     | module binds the session. Both answers come from one resolver.
     */
    Route::get('/manage/unlock-rules', [UnlockRuleController::class, 'index']);
    Route::get('/manage/class-sessions/{session}/unlock-exemptions', [UnlockRuleController::class, 'exemptions']);

    Route::middleware('throttle:authoring')->group(function (): void {
        Route::post('/manage/unlock-rules', [UnlockRuleController::class, 'store']);
        Route::post('/manage/class-sessions/{session}/unlock-exemptions', [UnlockRuleController::class, 'exempt']);
    });

    // Handed-in papers, for staff holding `attempts.view.all` (the dashboard card).
    Route::get('/manage/attempts', [StaffAttemptController::class, 'index']);

    // Attempts (student-facing).
    Route::post('/exams/{examUuid}/attempts', [AttemptController::class, 'start']);
    Route::post('/attempts/{attemptUuid}/submit', [AttemptController::class, 'submit']);
    // The answers so far on a timed sitting — what the clock marks if «سلّم» never comes.
    Route::put('/attempts/{attemptUuid}/answers', [AttemptController::class, 'saveDraft']);
    Route::get('/attempts/{attemptUuid}', [AttemptController::class, 'show']);
});
