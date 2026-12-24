<?php

declare(strict_types=1);

use App\Modules\Compliance\Http\Controllers\BreachReportController;
use App\Modules\Compliance\Http\Controllers\DataRequestController;
use App\Modules\Compliance\Http\Controllers\Manage\BreachController;
use App\Modules\Compliance\Http\Controllers\Manage\ComplianceRequestController;
use App\Modules\Compliance\Http\Controllers\Manage\OffboardingController;
use App\Modules\Compliance\Http\Controllers\PrivacyCategoryController;
use App\Modules\Compliance\Http\Controllers\PrivacyConsentController;
use App\Modules\Compliance\Http\Controllers\TeachingOffboardingController;
use Illuminate\Support\Facades\Route;

/*
 * Routes for the Compliance module.
 *
 * `App\Shared\Modules\Module` adds the `/api/v1` prefix and the `api` middleware
 * group automatically — do not repeat either here.
 *
 * Every limiter is NAMED. An inline `throttle:20,1` is banned: `ThrottleRequests`
 * keys guests on `domain|ip` with no route in the hash, so every inline limit
 * shares one counter and the strictest wins for the whole site.
 */

/*
| The catalogue and the policy text — PUBLIC, and that is a decision.
|
| ⚠️ A PRIVACY POLICY BEHIND A LOGIN IS NOT PUBLISHED. Someone deciding whether to
| create an account for their child has to be able to read what will be collected
| BEFORE creating it, and the categories are the policy in structured form. There
| is nothing here about any person — it is what the platform collects, not what it
| holds about anyone.
*/
Route::middleware('throttle:public')->group(function (): void {
    Route::get('/privacy/categories', [PrivacyCategoryController::class, 'index']);
    Route::get('/privacy/policy', [PrivacyCategoryController::class, 'policy']);

    /*
    | Reporting a leak — UNAUTHENTICATED, and FR-040's word «معلَن» is why.
    |
    | ⚠️ A REPORTING PATH BEHIND A LOGIN IS A PATH THE PEOPLE MOST LIKELY TO USE IT
    | CANNOT REACH. The best-known leaks are reported by outside security
    | researchers who hold no account, and requiring one restricts the report to
    | the population least likely to be making it.
    |
    | Three constraints are what make it safe to publish, and all three are
    | elsewhere: the named limiter here, a response that is a CONSTANT so the route
    | never becomes an oracle ({@see BreachReportController}), and the scope fields
    | being absent from the request so nobody can assert the size of an incident
    | into our own record of it ({@see ReportBreachRequest}).
    */
    Route::post('/privacy/breach-reports', [BreachReportController::class, 'store'])
        ->middleware('throttle:breach-report');
});

Route::middleware('auth:sanctum')->group(function (): void {
    /*
     | Changing which optional categories are consented to (FR-007).
     |
     | ⚠️ THERE IS NO `POST /privacy/consents` HERE, ON PURPOSE.
     | `Payments\Http\Controllers\TermsConsentController::index/store` has served
     | every `ConsentDocument` since 006 — `data_processing` included — with the
     | ip, the user agent, the version from the registry and the guardian check
     | already in place. A second endpoint doing the same thing would be a second
     | writer to a legal record.
     |
     | `throttle:data-rights` keys on the ACCOUNT, never the address: a family
     | behind one router shares an address, and a guardian may hold several
     | children.
     */
    Route::put('/privacy/consents/categories', [PrivacyConsentController::class, 'update'])
        ->middleware('throttle:data-rights');

    /*
    | Data-rights requests (FR-015 · FR-019).
    |
    | ⚠️ `throttle:data-rights` ON `/download` AS WELL AS ON `POST`. The expensive
    | half is not only the creation: a download is a signed link minted per press,
    | and an unthrottled one is a mint. The limiter keys on the ACCOUNT, never the
    | address — a family behind one router shares an address, and a guardian may
    | hold several children.
    |
    | ⚠️ AND `{dataRequest}` BINDS BY UUID with a policy behind it, never a scope:
    | `data_requests` is platform-owned and carries no `workspace_id`, and a student
    | is a member of no workspace — so no global scope touches this table on any
    | route a student can reach. `DataRequestPolicy` is the entire guard.
    */
    Route::middleware('throttle:data-rights')->group(function (): void {
        Route::post('/privacy/requests', [DataRequestController::class, 'store']);
        Route::get('/privacy/requests/{dataRequest}/download', [DataRequestController::class, 'download']);
    });

    Route::get('/privacy/requests', [DataRequestController::class, 'index']);

    /*
    | A teacher asking to leave (US6 · FR-033 · FR-034).
    |
    | ⚠️ THIS HALF DID NOT EXIST. The whole flow sat behind a platform permission
    | while the user story reads "a teacher asks to leave", so the person the story
    | is about had no way in. The controller answers to `owner_user_id` — an
    | assistant with a broad role must not be able to wind down somebody else's
    | business — and it carries no `execute`.
    |
    | `throttle:data-rights` on the write: the request fans out a notification to
    | every student in the workspace and opens an export, which is the most
    | expensive button a teacher has.
    */
    Route::get('/teaching/offboarding', [TeachingOffboardingController::class, 'show']);
    Route::get('/teaching/offboarding/content', [TeachingOffboardingController::class, 'content']);
    Route::post('/teaching/offboarding', [TeachingOffboardingController::class, 'store'])
        ->middleware('throttle:data-rights');

    /*
    | The data-protection officer's queue (FR-026 · FR-043).
    |
    | ⚠️ NO `can:` MIDDLEWARE — the authorisation is `$this->authorize()` INSIDE each
    | method, which is the shape every other controller in this repository uses.
    | `can:` appears nowhere else here, and a route-level gate cannot see the row it
    | is deciding about.
    |
    | ⚠️ AND EXECUTION IS SEPARATE FROM CREATION ON PURPOSE. An erasure opened by a
    | family waits here until a person runs it: that is FR-019's announced execution
    | period, and it is what writes `executed_by_user_id`.
    */
    Route::prefix('manage/compliance')->group(function (): void {
        Route::get('/requests', [ComplianceRequestController::class, 'index']);
        Route::post('/requests/{dataRequest}/execute', [ComplianceRequestController::class, 'execute'])
            ->middleware('2fa.required');
        Route::post('/requests/{dataRequest}/refuse', [ComplianceRequestController::class, 'refuse'])
            ->middleware('2fa.required');

        /*
        | A teacher's exit, finalised (FR-032 · SC-013).
        |
        | ⚠️ THE OFFICER COMPLETES AND THE TEACHER NEVER DOES. Completion revokes
        | access, ends every membership in the workspace and fixes the recordings'
        | retention, none of it reversible — and FR-032 makes it conditional on
        | money being settled in BOTH directions. A teacher pressing their own
        | complete button would be signing off on their own settlement.
        */
        Route::get('/offboardings', [OffboardingController::class, 'index']);
        Route::post('/offboardings/{teacherOffboarding}/execute', [OffboardingController::class, 'execute'])
            ->middleware('2fa.required');

        /*
        | The breach queue (FR-040 · SC-020).
        |
        | ⚠️ `PATCH` AND NOT `POST /{report}/advance`. Triage is mostly editing the
        | scope of an incident as it becomes known — a verb-shaped route for that
        | invites a second one for every field, and the status is one of the things
        | being edited rather than a separate ceremony.
        */
        Route::get('/breach-reports', [BreachController::class, 'index']);
        // `2fa.required` because it stamps the moment two legal notifications were
        // made — and the panel's buttons ask `TwoFactorMandate` for the same
        // operation, so both doors give the one answer.
        Route::patch('/breach-reports/{breachReport}', [BreachController::class, 'update'])
            ->middleware('2fa.required');

        Route::post('/holds', [ComplianceRequestController::class, 'hold'])
            ->middleware('2fa.required');
        // A release, not a destruction — the row is the record that an erasure was
        // suspended. See `LegalHoldPolicy::delete()`.
        Route::delete('/holds/{legalHold}', [ComplianceRequestController::class, 'release'])
            ->middleware('2fa.required');
    });
});

/*
| The archive itself.
|
| ⚠️ SIGNED, AND WITHOUT `auth:sanctum` — the same shape as `/playback/{grant}`,
| and for the same reason: a browser following a redirect to another origin does
| not forward an `Authorization` header, so a token-guarded stream behind a `302`
| simply does not work. The five-minute signature IS the credential FR-018
| describes, and the controller re-reads `export_expires_at` before writing a byte,
| so a signature that outlives the archive opens nothing.
*/
/*
| ⚠️ `throttle:public`, NOT `throttle:data-rights`, AND THE DIFFERENCE IS A GLOBAL
| BUCKET. The data-rights limiter keys on `'user:'.$request->user()?->getKey()` —
| and this route deliberately carries no `auth:sanctum`, so `user()` is null and
| every anonymous hit shares the key `'user:'`. Six a minute for the WHOLE
| PLATFORM: the second person to download their archive in the same minute is
| refused their own file. That is the inline-throttle shared-counter defect wearing
| a named limiter, which is precisely what naming them was meant to prevent.
| `throttle:public` is guest-keyed by address, which is the only key there is here.
*/
Route::middleware(['signed', 'throttle:public'])
    ->get('/privacy/exports/{dataRequest}', [DataRequestController::class, 'stream'])
    ->name('compliance.exports.stream');
