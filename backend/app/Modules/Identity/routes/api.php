<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\AccountPhotoController;
use App\Modules\Identity\Http\Controllers\AccountTimezoneController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\FamilyController;
use App\Modules\Identity\Http\Controllers\PanelHandoffController;
use App\Modules\Identity\Http\Controllers\ParentController;
use App\Modules\Identity\Http\Controllers\ReferralController;
use App\Modules\Identity\Http\Controllers\SessionController;
use App\Modules\Identity\Http\Controllers\StudentProfileController;
use App\Modules\Identity\Http\Controllers\TwoFactorController;
use App\Shared\Middleware\RefuseStaleWorkspace;
use Illuminate\Support\Facades\Route;

/*
| ⚠️ The invitation-only door. It carried NO middleware at all until 2026-08-29 —
| the one unthrottled account-minting endpoint on the platform, and the one that
| skipped `RegisterStudent` and therefore the guardian gate for minors.
*/
Route::post('/auth/register', [AuthController::class, 'register'])
    ->middleware(['guest.only', 'throttle:registration', 'idempotent']);
Route::post('/auth/register/student', [AuthController::class, 'registerStudent'])
    ->middleware(['guest.only', 'throttle:registration', 'idempotent']);
Route::post('/auth/register/parent', [ParentController::class, 'register'])
    ->middleware(['guest.only', 'throttle:registration', 'idempotent']);
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');

/*
| ⛔ OUTSIDE `auth:sanctum`, AND THE SIGNATURE IS THE GUARD. The link is opened from
| a mail client — a browser tab with no token in it — so behind `auth:sanctum` it
| answered 401 to every person who registered (measured 2026-09-25, the day after
| real mail went live). `signed` covers `{id}` and `{hash}`: neither can be edited
| without invalidating the URL, which is exactly what makes the id safe to trust.
|
| ⚠️ THE SIGNATURE IS CHECKED IN `verifyEmail()`, NOT BY THE `signed` MIDDLEWARE
| (2026-09-27). The middleware answers an EXPIRED link — the ordinary case, a
| mail opened the next day — with a raw 403 page, so the person never reached
| `/login?verified=0` and its «resend» prompt. Same check, same strictness; only
| the refusal is a redirect now. Nothing is written before it passes.
*/
Route::get('/auth/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware(['throttle:public'])
    ->name('verification.verify');

/*
| جسرُ لوحةِ الإدارة — يُطلَبُ بالرمزِ القائمِ ويُصرَفُ مرّةً واحدة.
|
| `auth:sanctum` لأنّه لا يُسأَلُ إلّا بالمفتاحِ الذي في اليد، ومحدِّدٌ مسمّى
| باسمِه لأنّ هذا هو الموضعُ الذي يُصنَعُ فيه مفتاحُ دخول.
|
| ⛔ كانَ `throttle:auth`، ومفتاحُه الثاني `email:` + حقلٌ لا يحملُه هذا الطلب —
| فكانَ دلواً واحداً لكلِّ الحسابات، وخمسُ ضغطاتٍ من أيِّ طالبٍ تُغلِقُ الجسرَ على
| كلِّ مسؤول. `panel-handoff` مفتاحُه الحسابُ وحدَه.
*/
Route::post('/auth/panel-ticket', [PanelHandoffController::class, 'mint'])
    ->middleware(['auth:sanctum', 'throttle:panel-handoff']);
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth');
// ⚠️ `throttle:auth` LIKE ITS TWO SIBLINGS ABOVE. The `api` group applies no
// default limiter, so without this the endpoint is an unlimited account-existence
// oracle — the broker's status distinguishes "no such account" from "bad token" —
// and every attempt spends a bcrypt comparison on the shared worker pool.
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth');

/*
| Asked only after the token is already gone, which is why it carries no auth:
| requiring one would make the question unanswerable. Two fields, no PII, and
| the uuid is something the client has held since sign-in.
*/
Route::get('/auth/sessions/{uuid}/end-reason', [SessionController::class, 'endReason'])
    ->middleware('throttle:public');

/*
| The second half of a sign-in, so it carries no token — there is none yet. The
| challenge is what stands in for one. Its limiter keys on the ACCOUNT the
| challenge belongs to as well as on the challenge and the IP: whoever is guessing
| holds the password and can mint a fresh challenge at will, and six digits are
| brute-forceable from a botnet otherwise. `CompleteTwoFactorChallenge` also
| spends a challenge after five wrong answers.
*/
Route::post('/auth/2fa/challenge', [TwoFactorController::class, 'challenge'])
    ->middleware('throttle:two-factor-challenge');

Route::middleware('auth:sanctum')->group(function (): void {
    // A stale tab must always be able to sign out — see RefuseStaleWorkspace.
    Route::post('/auth/logout', [AuthController::class, 'logout'])
        ->withoutMiddleware(RefuseStaleWorkspace::class);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/panel-signout', [PanelHandoffController::class, 'signOut'])
        ->withoutMiddleware(RefuseStaleWorkspace::class)
        ->middleware('throttle:panel-handoff');
    // ⛔ It checks the CURRENT password when the email changes, so it shares
    // the `change-password` bucket: one per-account budget for every door that
    // guesses it (security scan 2026-10-10, F4).
    Route::patch('/auth/me', [AuthController::class, 'updateProfile'])
        ->middleware('throttle:change-password');
    /*
    | ⛔ It had NO limiter until 2026-09-27: a stolen bearer token could guess
    | the current password here without end, a bcrypt comparison per try. Its
    | OWN limiter, keyed by the account, and NOT `throttle:auth` — that one's
    | second key is `email:` + a field this request does not carry, so it would
    | be one bucket for every account on the platform (the `panel-handoff`
    | defect above).
    */
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
        ->middleware('throttle:change-password');
    /*
    | صورةُ الحسابِ وبياناتُ الطالبِ الدراسيّة — بابانِ لم يكونا موجودَينِ إطلاقاً.
    |
    | ⚠️ `teacher_profiles.photo_path` و`student_profiles.avatar_path` كانَ لكلٍّ
    | منهما أربعةُ قرّاءٍ وبلا كاتبٍ واحدٍ في الشجرةِ كلِّها، فالحرفُ الأوّلُ في
    | دائرةٍ لم يكنْ احتياطاً بل الحالةَ الوحيدةَ التي يقدرُ عليها المنتَج.
    |
    | ولا مُعامِلَ مسارٍ في أيٍّ منها: لا شيءَ يُسمّى فلا فحصَ ملكيّةٍ يُنسى.
    */
    Route::post('/me/photo', [AccountPhotoController::class, 'store'])->middleware('throttle:upload');
    Route::delete('/me/photo', [AccountPhotoController::class, 'destroy']);
    Route::patch('/me/student-profile', [StudentProfileController::class, 'update']);
    // The clock this account reads (2026-09-25) — stamped by the browser on
    // sign-in when empty, and read by every server-rendered time.
    Route::put('/me/timezone', [AccountTimezoneController::class, 'update']);

    Route::get('/auth/2fa', [TwoFactorController::class, 'show']);
    Route::post('/auth/2fa/setup', [TwoFactorController::class, 'setup'])->middleware('throttle:two-factor');
    Route::post('/auth/2fa/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor');
    Route::delete('/auth/2fa', [TwoFactorController::class, 'destroy'])->middleware('throttle:two-factor');
    Route::post('/auth/2fa/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])
        ->middleware('throttle:two-factor');

    // Own devices only. A teacher never reads these, enrolment or not.
    Route::get('/auth/sessions', [SessionController::class, 'index']);
    Route::delete('/auth/sessions/{uuid}', [SessionController::class, 'destroy']);
    Route::post('/auth/email/verification-notification', [AuthController::class, 'sendVerificationEmail'])
        ->middleware('throttle:verification-mail');
    // Same path as the mailed GET, so the link's own signature covers it.
    Route::post('/auth/email/verify/{id}/{hash}', [AuthController::class, 'confirmEmail'])
        ->middleware('throttle:public');

    // Guardians and the students they follow. Replaces /parent/children, which
    // could only express "linked", not who may see what (spec 003).
    Route::get('/family/relations', [FamilyController::class, 'index']);
    Route::post('/family/relations', [FamilyController::class, 'store'])
        ->middleware('throttle:family-link');
    Route::get('/family/relations/{uuid}', [FamilyController::class, 'show']);
    /*
    | Spec 030 — the one route the product was missing. No named limiter: FR-012
    | bounds RE-REQUESTING, which is the store route; this body is empty, so a key
    | carrying the target would collapse to `{user}|`. It inherits the `api`
    | group's floor.
    */
    Route::post('/family/relations/{uuid}/accept', [FamilyController::class, 'accept']);
    Route::patch('/family/relations/{uuid}', [FamilyController::class, 'update']);
    Route::delete('/family/relations/{uuid}', [FamilyController::class, 'destroy']);

    /*
    | Invitations (spec 011 · US3 · FR-018 · FR-019).
    |
    | ⚠️ `/code` IS A `GET` THAT WRITES, and that is deliberate: a code is minted
    | on first read rather than at signup, so the millions of accounts that
    | predate this feature get one the moment they look. `IssueReferralCode` is
    | built for it — two concurrent loads of this page both find nothing and both
    | insert, and the loser would otherwise be a 500 on a read.
    |
    | Neither route binds a model and neither takes an id: the reader is always
    | themselves. `referrals` has no workspace scope behind it, so an implicit
    | binding would resolve anybody's row.
    */
    Route::get('/referrals/code', [ReferralController::class, 'code']);
    Route::get('/referrals', [ReferralController::class, 'index']);
});
