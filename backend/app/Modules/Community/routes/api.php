<?php

declare(strict_types=1);

use App\Modules\Community\Http\Controllers\AssistantController;
use App\Modules\Community\Http\Controllers\ChatAttachmentController;
use App\Modules\Community\Http\Controllers\ConversationController;
use App\Modules\Community\Http\Controllers\ConversationPresenceController;
use App\Modules\Community\Http\Controllers\InboxSettingsController;
use App\Modules\Community\Http\Controllers\Manage\AnnouncementController;
use App\Modules\Community\Http\Controllers\Manage\AssistantController as ManageAssistantController;
use App\Modules\Community\Http\Controllers\Manage\GradingSchemeController;
use App\Modules\Community\Http\Controllers\Manage\PeriodicReviewController as ManagePeriodicReviewController;
use App\Modules\Community\Http\Controllers\Manage\ReportCardSegmentController;
use App\Modules\Community\Http\Controllers\MessageController;
use App\Modules\Community\Http\Controllers\ModerationController;
use App\Modules\Community\Http\Controllers\ReportCardController;
use App\Modules\Community\Http\Controllers\SessionChatController;
use App\Modules\Community\Http\Controllers\StudentReviewController;
use Illuminate\Support\Facades\Route;

/*
| Spec 010 — the Community module's API surface.
|
| Auto-loaded by `App\Shared\Modules\Module::registerRoutes()`, which prefixes
| `/api/v1` and applies the `api` middleware group (and with it
| `EnsureCurrentWorkspace`). Never repeat either here.
|
| ⚠️ NO ROUTE A STUDENT CAN REACH BINDS A MODEL IMPLICITLY. A student is a member
| of no workspace at all, so `WorkspaceContext::id()` is null for them and
| `WorkspaceScope` adds no condition — an implicit `{conversation}` or
| `{message}` binding resolves ANY workspace's row before a single policy runs.
| Every identifier on those routes is a bare `uuid` resolved INSIDE the Action,
| after the membership check. The `RedeemReward` pattern from 009, literally.
|
| The `/manage/*` routes are the exception, and the exemption is the READER rather
| than the route: everybody who reaches one is a workspace member, so the scope
| resolves and another workspace's uuid 404s before the policy runs. Two of them
| take that exemption — `{assignment}` and `{review}` — and each says so where it
| is defined.
*/

Route::middleware('auth:sanctum')->group(function (): void {
    /*
    | The team screen (US1).
    |
    | ⚠️ `{assignment}` IS AN IMPLICIT BINDING, and the exemption
    | is the reader rather than the route: `assistant_assignments` is
    | workspace-scoped and everybody who can reach these three is a MEMBER, so the
    | scope resolves and another workspace's uuid 404s before the policy runs.
    | Nothing a student can reach may copy it.
    |
    | The writes carry `throttle:authoring`, the named limiter the bank and the
    | grading board already use — an inline `throttle:N,M` shares one bucket with
    | every other inline limit on the platform.
    */
    Route::get('/manage/assistants', [ManageAssistantController::class, 'index']);
    Route::get('/manage/assistants/courses', [ManageAssistantController::class, 'courses']);

    Route::middleware('throttle:authoring')->group(function (): void {
        Route::put('/manage/assistants/{assignment}/scope', [ManageAssistantController::class, 'scope']);
        Route::put('/manage/assistants/{assignment}/teacher', [ManageAssistantController::class, 'teacher']);
        Route::delete('/manage/assistants/{assignment}', [ManageAssistantController::class, 'destroy']);
    });

    // The assistant's own view of where they work. No permission: the filter is
    // their own id, which is ownership and not authorisation.
    Route::get('/assistants/me', [AssistantController::class, 'me']);

    /*
    | The private chat (US2).
    |
    | ⚠️ `{conversation}` AND `{message}` ARE STRINGS, NOT MODELS. Every one of
    | these is reachable by a student, and a student is a member of no workspace —
    | so `WorkspaceScope` adds no condition for them and an implicit binding would
    | resolve ANOTHER teacher's row before a policy ran. Resolved inside the
    | Actions, after the check.
    |
    | Writes carry `throttle:chat-write`, whose ceiling is a `platform_settings`
    | row. Reads are unthrottled: they are scoped to the caller's own threads, and
    | a limit on reading a chat is a limit on scrolling one.
    */
    Route::get('/conversations', [ConversationController::class, 'index']);

    /*
    | The list's green dots — «online on the platform» for the other end of each
    | of the reader's OWN private threads. No parameter: nobody can ask about a
    | person they share no thread with. Polled by the sidebar, so it sits on the
    | read side and answers from a shared ten-second cache.
    */
    Route::get('/conversations/online', [ConversationPresenceController::class, 'index']);
    Route::get('/conversations/{conversation}/messages', [MessageController::class, 'index']);

    /*
    | «تواصل مع المدرّس» (2026-09-28): what the button may do for this reader
    | with this teacher — one entry per student they may write as. A read, so no
    | write bucket; the workspace is a query string resolved inside the Action.
    */
    Route::get('/conversations/contact-options', [ConversationController::class, 'contactOptions']);
    Route::get('/conversations/recipient', [ConversationController::class, 'recipient']);

    /*
    | The teacher's «استقبال رسائل من غير المشتركين». `settings.update` inside the
    | controller — the tenant owner's permission, which no assistant holds.
    */
    Route::get('/inbox-settings', [InboxSettingsController::class, 'show']);
    Route::put('/inbox-settings', [InboxSettingsController::class, 'update'])
        ->middleware('throttle:authoring');

    Route::middleware('throttle:chat-write')->group(function (): void {
        /*
        | ⚠️ AND A SECOND, TIGHTER BUCKET OF ITS OWN (2026-09-28). This request
        | now opens a thread with a teacher who may never have heard of the
        | sender, so `chat-write`'s thirty a minute would let one account open
        | threads with thirty teachers a minute. `conversation-start` counts
        | threads, not lines.
        */
        Route::post('/conversations', [ConversationController::class, 'store'])
            ->middleware('throttle:conversation-start');
        Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store']);
        Route::delete('/messages/{message}', [MessageController::class, 'destroy']);
        Route::post('/messages/{message}/helpful', [SessionChatController::class, 'helpful']);

        /*
        | Close the room's discussion, or open it again — `chat.moderate`.
        |
        | On the write bucket with the rest: it is a write, and a teacher toggling
        | it during a lesson presses it a handful of times, not a hundred.
        */
        Route::post('/conversations/{conversation}/lock', [SessionChatController::class, 'lock']);

        /*
        | Stop one person writing in one thread, and lift it (021 · FR-047).
        |
        | ⚠️ ON `chat-write` AND NOT ON `moderation-write`. That bucket guards the
        | workspace-wide ban and the hiding of messages, which are heavy and rare;
        | a teacher quieting two students during one lesson presses this a handful
        | of times in the same minutes they are answering questions, and sharing
        | the rarer bucket would refuse the second one.
        |
        | `{conversation}` is an implicit binding on the `{assignment}` exemption:
        | both routes need `chat.moderate`, so every reader is a workspace MEMBER
        | and another workspace's uuid 404s before the policy runs.
        */
        Route::post('/conversations/{conversation}/write-bans', [SessionChatController::class, 'ban']);
        Route::delete('/conversations/{conversation}/write-bans', [SessionChatController::class, 'liftBan']);

        /*
        | Somewhere to put a picture or a voice note (`FR-060`).
        |
        | ⚠️ ON THE WRITE BUCKET, because it IS a write: it creates a `media_assets`
        | row and reserves storage at the provider. Left on the read side, a script
        | could mint upload tickets faster than any ceiling could refuse the files.
        */
        Route::post('/conversations/{conversation}/attachments', [ChatAttachmentController::class, 'store']);

        /*
        | «The bytes are there» — for the chat, not through the lesson door.
        |
        | ⚠️ `/media/assets/{asset}/complete` ASKS `LESSONS_MANAGE`, so every
        | student picture was refused AFTER it had uploaded (production,
        | 2026-09-28). Both segments are strings resolved inside the Action, for
        | the reason at the top of this file: an implicit `{asset}` binding
        | resolves any workspace's row for a student before a policy runs.
        */
        Route::post(
            '/conversations/{conversation}/attachments/{asset}/complete',
            [ChatAttachmentController::class, 'complete'],
        );
    });

    /*
    | The public rooms (US3).
    |
    | ⚠️ RESOLVING IS A `GET` THAT MAY WRITE THE ROOM, and it is idempotent by a
    | unique index rather than by a second endpoint nobody remembers to call. See
    | `ResolveSessionConversation`.
    */
    Route::get('/class-sessions/{session}/chat', [SessionChatController::class, 'session']);
    Route::get('/lessons/{lesson}/chat', [SessionChatController::class, 'lesson']);

    /*
    | The group's thread (021 · US4). A bare uuid, like everything else a student
    | can reach — resolved inside the Action, after the membership check.
    */
    Route::get('/cohorts/{cohort}/chat', [SessionChatController::class, 'cohort']);

    /*
    | ⚠️ REPORTING HAS ITS OWN BUCKET. Somebody throttled for writing must still be
    | able to report what is being written at them — share one counter with
    | `chat-write` and the loudest participant in a room silences the complaint
    | about themselves.
    */
    Route::post('/messages/{message}/report', [ModerationController::class, 'report'])
        ->middleware('throttle:chat-report');

    // A public review, through the SAME moderation path and the same bucket
    // (FR-034). `{review}` is a bare uuid resolved inside the Action: this one is
    // reachable by a student, so it takes no implicit binding.
    Route::post('/reviews/{review}/report', [ModerationController::class, 'reportReview'])
        ->middleware('throttle:chat-report');

    /*
    | The periodic assessment (US4).
    |
    | ⚠️ THE TWO SIDES ARE TWO ROUTES WITH TWO DIFFERENT BINDING RULES, on purpose.
    | `{review}` on the manage side is an implicit binding, safe because every
    | reader there is a workspace MEMBER — the `{assignment}` exemption above.
    | `/students/me/reviews` is reachable by a student, who is a member of nothing,
    | so it takes no identifier at all and filters on the caller's own id.
    |
    | Writes carry `throttle:authoring`, the named limiter the bank and the grading
    | board already use.
    */
    Route::get('/manage/students/{student}/reviews', [ManagePeriodicReviewController::class, 'index']);

    Route::middleware('throttle:authoring')->group(function (): void {
        Route::post('/manage/periodic-reviews', [ManagePeriodicReviewController::class, 'store']);
        Route::post('/manage/periodic-reviews/{review}/publish', [ManagePeriodicReviewController::class, 'publish']);
    });

    Route::get('/students/me/reviews', [StudentReviewController::class, 'index']);

    /*
    | The cumulative report card (US5).
    |
    | ⚠️ NO `POST /manage/report-cards` ANYWHERE. A card spans every teacher the
    | student studies with, so a teacher who could generate one either reads a
    | colleague's grades or produces a single-segment card that is then shown as
    | the student's whole record — and `SC-012` passes green on any installation
    | with one workspace. It is built by a scheduled platform job; the teacher
    | reads their own SEGMENT, which is a different query against a different
    | table and therefore cannot carry anybody else's row.
    |
    | ⚠️ AND THE STUDENT'S ROUTES TAKE A BARE UUID, never an implicit binding.
    | `report_cards` carries no `workspace_id` by design and a student is a member
    | of no workspace, so `WorkspaceScope` adds no condition here at all — an
    | implicit `{card}` would resolve any child's card on the platform.
    */
    Route::get('/manage/report-card-segments', [ReportCardSegmentController::class, 'index']);

    Route::get('/manage/grading-schemes', [GradingSchemeController::class, 'index']);
    Route::post('/manage/grading-schemes', [GradingSchemeController::class, 'store'])
        ->middleware('throttle:authoring');

    Route::get('/report-cards', [ReportCardController::class, 'index']);
    Route::get('/report-cards/{uuid}', [ReportCardController::class, 'show']);

    // `report-card-render` is per-minute AND per-day, the `data-rights` shape:
    // this is the other endpoint that hands over a document assembling
    // everything the platform knows about one person, and a per-minute limit
    // alone lets a patient loop spend the whole day's budget.
    Route::get('/report-cards/{uuid}/download', [ReportCardController::class, 'download'])
        ->middleware('throttle:report-card-render');

    /*
    | Announcements (US6).
    |
    | ⚠️ NO REPLY ROUTE, AND THE ABSENCE IS `FR-045` ITSELF. A reply endpoint on a
    | message sent to three hundred people is a three-hundred-way thread with no
    | moderation surface; the answer goes to the private conversation, which is
    | one tap away and already moderated.
    |
    | ⚠️ AND NO STUDENT ROUTE EITHER. `FR-044` makes the notification centre the
    | delivery, so the recipient's whole surface is the bell — which is also why
    | the notification body carries the announcement verbatim rather than a link
    | to a screen that does not exist.
    |
    | `{announcement}` is an implicit binding on the `{assignment}`/`{review}`
    | exemption: every reader here is a workspace MEMBER, so another teacher's
    | uuid 404s before the policy runs.
    |
    | ⚠️ `throttle:announcement-publish` IS THE TIGHTEST LIMITER IN THE PRODUCT and
    | it guards our reputation rather than our CPU (FR-048): one publish reaches
    | every student in scope, and a teacher who can do that sixty times a minute
    | is a teacher who can make three hundred families mute the bell.
    */
    Route::get('/manage/announcements', [AnnouncementController::class, 'index']);

    Route::middleware('throttle:announcement-publish')->group(function (): void {
        Route::post('/manage/announcements', [AnnouncementController::class, 'store']);
        Route::post('/manage/announcements/{announcement}/publish', [AnnouncementController::class, 'publish']);
        Route::patch('/manage/announcements/{announcement}', [AnnouncementController::class, 'update']);
        Route::delete('/manage/announcements/{announcement}', [AnnouncementController::class, 'destroy']);
    });

    // Hiding, banning, lifting — all rows, and there is no DELETE.
    Route::post('/moderation/actions', [ModerationController::class, 'store'])
        ->middleware('throttle:moderation-write');
});

/*
| The bytes themselves (`FR-061`).
|
| ⚠️ OUTSIDE THE `auth:sanctum` GROUP AND GUARDED BY `signed`, BECAUSE AN `<img>`
| CARRIES NO BEARER TOKEN. The same fact put captions behind a grant URL in 019.
| The signature is minted inside `MessageResource`, which only renders for a
| reader `ConversationPolicy::view()` has already admitted, and it lasts fifteen
| minutes — a short-lived capability, named as one rather than dressed up as an
| authorisation check.
|
| ⚠️ AND IT IS NOT A PUBLIC ROUTE IN THE `publiclyListed()` SENSE. Nothing here is
| reachable without a signature, so `PublicExposureTest`'s allowlist does not
| apply — but the route is unauthenticated, so it carries a named limiter like
| every other unauthenticated write-adjacent surface on the platform. Its OWN
| limiter (`chat-media`), not `public`: see `registerRateLimiters()`.
|
| ⚠️ AND WITHOUT THE `api` GROUP'S FLOOR. `throttleApi()` puts `throttle:api` on
| every route in the group, and for a guest — which an `<img>` always is, it
| carries no token — that is 120 a minute per IP, shared with every other guest
| request from the address, and it runs BEFORE this route's own limiter. So the
| real ceiling stayed 120 however generous `chat-media` was (re-review of #278).
| The signature guards the bytes; `chat-media` alone bounds the flood.
*/
Route::get('/chat-media/{message}', [ChatAttachmentController::class, 'show'])
    ->middleware(['signed', 'throttle:chat-media'])
    ->withoutMiddleware('throttle:api')
    ->name('chat.attachment');

/*
| The report card PDF itself.
|
| ⛔ INSIDE THE BEARER-TOKEN GROUP SINCE 2026-09-05, AND THIS BLOCK USED TO ARGUE
| THE OPPOSITE. The argument was that a browser following a `302` or a print
| dialog sends no `Authorization` header — true, and irrelevant here: nothing
| navigates to this URL. `download()` returns it as JSON and the client fetches
| it with its token (`api.ts`'s `download()` helper). Left anonymous, the `reader`
| parameter inside the signature had nothing to be compared against, so the link
| was a bearer capability over a named minor's grades for anyone who saw it.
|
| The signature STAYS as well — it is the five-minute bound, and it is what makes
| a forwarded link expire rather than merely belong to somebody else.
|
| ⚠️ `throttle:public`, NOT `throttle:report-card-render`. There is an account
| here now, so that limiter would key correctly — but the per-render budget is
| deliberately spent once, in `download()`, and charging it twice for one document
| would halve a family's real allowance.
*/
Route::get('/report-card-files/{uuid}', [ReportCardController::class, 'file'])
    ->middleware(['auth:sanctum', 'signed', 'throttle:public'])
    ->name('report-cards.file');
