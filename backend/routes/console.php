<?php

use App\Modules\Analytics\Jobs\RollUpPlatformMetricsJob;
use App\Modules\Analytics\Jobs\SendScheduledReportsJob;
use App\Modules\Assessments\Jobs\CloseTimedOutAttemptsJob;
use App\Modules\Assessments\Jobs\MarkMissedSubmissionsJob;
use App\Modules\Assessments\Jobs\RollUpQuestionStatsJob;
use App\Modules\Community\Jobs\BuildReportCardsJob;
use App\Modules\Compliance\Jobs\PruneExpiredExportsJob;
use App\Modules\Compliance\Jobs\RetryStalledDataRequestsJob;
use App\Modules\Compliance\Jobs\RunRetentionSweepJob;
use App\Modules\Gamification\Jobs\CloseLeaderboardWeekJob;
use App\Modules\Gamification\Jobs\PruneOldLeaderboardsJob;
use App\Modules\Gamification\Jobs\ReconcileGamificationJob;
use App\Modules\Gamification\Jobs\RollUpLeaderboardsJob;
use App\Modules\Identity\Jobs\EndIdleAuthSessionsJob;
use App\Modules\Identity\Jobs\EnforceAuthSessionCapJob;
use App\Modules\Identity\Jobs\TransferDataOwnershipJob;
use App\Modules\LiveSessions\Jobs\CloseStaleSessionsJob;
use App\Modules\LiveSessions\Jobs\ExpirePrivateSessionRequestsJob;
use App\Modules\LiveSessions\Jobs\ExpireSessionRescheduleRequestsJob;
use App\Modules\LiveSessions\Jobs\RetryPendingRecordingsJob;
use App\Modules\LiveSessions\Jobs\SendSessionRemindersJob;
use App\Modules\Marketplace\Jobs\SyncResponseRatesJob;
use App\Modules\Media\Jobs\PruneExpiredGrantsJob;
use App\Modules\Media\Jobs\PruneUnusedUploadsJob;
use App\Modules\Media\Jobs\ReconcileAssetStatus;
use App\Modules\Payments\Jobs\ChargeUnbilledDeliveriesJob;
use App\Modules\Payments\Jobs\EvaluateCreditLimitsJob;
use App\Modules\Payments\Jobs\ExpireCreditLotsJob;
use App\Modules\Payments\Jobs\ExpireSubscriptionsJob;
use App\Modules\Payments\Jobs\ExpireUnpaidCouponOrdersJob;
use App\Modules\Payments\Jobs\NotifyDormantBalancesJob;
use App\Modules\Payments\Jobs\PruneRefusedCallbacksJob;
use App\Modules\Payments\Jobs\ReconcileCreditBalancesJob;
use App\Modules\Payments\Jobs\ReconcilePaymentsJob;
use App\Modules\Payments\Jobs\SweepStaleCreditHoldsJob;
use App\Modules\Schools\Jobs\PruneOrphanSchoolBookFiles;
use App\Modules\Settlement\Jobs\CloseDueSettlementPeriodsJob;
use App\Modules\Settlement\Jobs\ReleasePendingUnitsJob;
use App\Modules\Whiteboard\Jobs\PruneBoardFilesJob;
use App\Modules\Whiteboard\Jobs\SweepWhiteboardJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| The platform's calendar — «Sunday dawn», «the day is over», «a birthday» — for
| every schedule below that answers a question about a DATE rather than a moment.
|
| ⚠️ ONE DECLARATION, READ FROM `config('sessions.timezone')` (`SESSIONS_TIMEZONE`,
| default Asia/Qatar). This file used to spell the zone as a literal on eight
| lines, beside `config/sessions.php` and `config/notifications.php` each declaring
| it again — four places for one fact, which agree until the first one moves.
| `ScheduleTimezoneTest` fails the build if a literal zone comes back here.
|
| ⚠️ CONFIG, NOT THE `platform_settings` ROW `SessionSettings::timezone()` READS.
| This file is loaded when `schedule:work` BOOTS — a long-lived process — and by
| every artisan command, `migrate` on an empty database included. A database or
| cache read here would take the scheduler (and a fresh deploy) down with the
| store, and a panel edit would change nothing until the process restarted
| anyway. So the panel row governs how times are displayed and counted; the
| schedule follows the environment, and moving it means changing
| `SESSIONS_TIMEZONE` and restarting the scheduler.
*/
$platformTimezone = (string) config('sessions.timezone');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| إعادةُ بناءِ فهارسِ البحثِ كلِّها — يُناديها `scripts/deploy.sh` مرّةً حينَ تتغيّرُ
| نسخةُ Meilisearch (مجلّدُ بياناتٍ جديدٌ فارغ)، وتُشغَّلُ باليدِ بعدَ أيِّ فقدٍ للفهرس.
|
| ⚠️ **الإعداداتُ قبلَ الوثائق.** Meilisearch يرفضُ مرشِّحاً على خاصيّةٍ لم تُعلَن
| (`SearchIndexSettingsTest`)، فاستيرادٌ يسبقُ الإعداداتِ يتركُ ثوانيَ يردُّ فيها كلُّ
| بحثٍ في البنكِ والكورساتِ بـ٥٠٠. وتحديثُ إعداداتِ فهرسٍ غيرِ موجودٍ يُنشئُه.
|
| ⚠️ **والقائمةُ هي مفاتيحُ `scout.meilisearch.index-settings` لا قائمةٌ ثانية.**
| نموذجٌ قابلٌ للبحثِ غائبٌ عنها يُسقِطُ `SearchIndexSettingsTest`، فلا يُنسى هنا.
|
| يُشغَّلُ بـ`SCOUT_QUEUE=false` كي يكونَ الاستيرادُ داخلَ الأمرِ نفسِه لا مهامَّ في
| الطابور: النشرةُ تكتبُ علامةَ «تمّ» بعدَه، وعلامةٌ فوقَ مهامَّ لم تُصرَفْ كذبة.
*/
Artisan::command('search:rebuild-indexes', function (): int {
    if ($this->call('scout:sync-index-settings') !== 0) {
        return 1;
    }

    foreach (array_keys((array) config('scout.meilisearch.index-settings', [])) as $model) {
        if ($this->call('scout:import', ['model' => $model]) !== 0) {
            return 1;
        }
    }

    return 0;
})->purpose('Recreate every search index: settings first, then every searchable model');

// Playback grants outlive their usefulness by a week so a support question about
// last Tuesday can still be answered. Staggered off the retention sweep at 03:30
// — which is what now holds the slot the notification prune used to — because two
// bulk deletes on the same minute is one lock contention nobody planned for.
/*
| نبضةُ المجدوِل، وهي الشيءُ الوحيدُ الذي يُخلّفُه `schedule:work` حيّاً.
|
| ⚠️ `restart: unless-stopped` يُعيدُ تشغيلَ ما **خرج**، ولا يرى ما **علّق** —
| وعمليّةٌ حيّةٌ لا تُنفّذُ شيئاً تبدو سليمةً للأبد. ولا أمرَ حالةٍ للمجدوِل كما
| لـHorizon (`horizon:status`)، فلا شيءَ يُسأل. فيلمسُ ملفّاً كلَّ دقيقة،
| و`healthcheck` الحاويةِ يقرأُ عمرَه: تأخُّرٌ فوقَ ثلاثِ دقائقَ يعني أنّ
| المجدوِلَ توقّفَ عن الدوران.
|
| ⚠️ وملفٌّ لا `Cache::put`: الذاكرةُ في الإنتاجِ Redis، فسائقٌ ساقطٌ يجعلُ
| النبضةَ تفشلُ ويُتَّهَمُ المجدوِلُ بعطبٍ ليسَ عطبَه. و`storage/app` مُجلَّدٌ
| مشترَكٌ يراهُ الفحصُ من داخلِ الحاويةِ نفسِها.
|
| ⚠️ ولا `->withoutOverlapping()` ولا سجلّ: لمسةُ ملفٍّ لا تتداخلُ مع نفسِها،
| وسطرُ سجلٍّ كلَّ دقيقةٍ يُغرِقُ السجلَّ الذي يُقرَأُ عندَ العطبِ الحقيقيّ.
*/
Schedule::call(static function (): void {
    touch(storage_path('app/scheduler-heartbeat'));
})->everyMinute()->name('scheduler-heartbeat');

/*
| Horizon's metrics are SNAPSHOTS, and nothing took one. The throughput and
| runtime graphs on /horizon are built from `horizon:snapshot`; unscheduled, the
| Metrics tab is empty and a slow queue has no history to compare against. Five
| minutes is Horizon's own recommendation, and `metrics.trim_snapshots` (24)
| keeps two hours of them.
*/
Schedule::command('horizon:snapshot')->everyFiveMinutes();

/*
| `failed_jobs` grows for ever unless something trims it. Thirty days: long
| enough that a failure noticed after a holiday can still be read in full — the
| full message lives THERE, never in the log (see LogHygieneTest) — and bounded
| so a job failing every night does not grow the table without end. 02:50, clear
| of every bulk delete between 03:15 and 03:45.
*/
Schedule::command('queue:prune-failed', ['--hours' => 720])->dailyAt('02:50');

// A bearer token nobody has presented for `auth.session_idle_days` is ended here,
// because the request-time guard only sees tokens that are still being used —
// and an abandoned one otherwise holds a device slot for ever. The same job ends
// `/admin` rows whose web session outlived `session.lifetime` (a dead one can
// therefore read `active` for up to a day). 02:40: before the
// 03:15–03:45 bulk deletes and the 03:30 retention sweep (which then sees these
// rows as ended), and off :05/:20/:35/:50.
Schedule::job(new EndIdleAuthSessionsJob, 'maintenance')->dailyAt('02:40');

Schedule::job(new PruneExpiredGrantsJob, 'maintenance')->dailyAt('03:45');

// Refused webhook records are written for anonymous callers, so they must expire.
Schedule::job(new PruneRefusedCallbacksJob, 'maintenance')->dailyAt('03:55');

// The safety net under each session's own delayed close. Hourly rather than
// nightly because what it repairs is a register nobody can read and a report no
// guardian received — and at :20, off both bulk deletes above, since a sweep
// that closes sessions has no business waiting behind a mass delete's locks.
// On `maintenance` rather than `default`: it walks every stale session with a
// provider call per row, which is not work to hold a sixty-second notification
// worker for.
Schedule::job(new CloseStaleSessionsJob, 'maintenance')->hourlyAt(20);

/*
| A private-session request nobody answered stops waiting (023 · FR-023).
|
| Every ten minutes rather than nightly because the deadline is a number an
| operator tunes: set to two hours from the panel, a nightly sweep would let a
| request sit for twenty more. The cost of asking is one query over
| `index(status, expires_at)` against a table that holds only live requests.
|
| ⚠️ NO `->withoutOverlapping()` HERE. It guards the DISPATCH — released before
| a worker even starts — so the guard is `WithoutOverlapping` middleware ON the
| job, with `expireAfter()` beneath it. See the job for why either alone is a
| defect.
*/
Schedule::job(new ExpirePrivateSessionRequestsJob)->everyTenMinutes();

/*
| A timed exam sitting whose clock ran out is submitted for the student, with
| the answers they saved (owner decision 2026-10-29). Every minute, because the
| result is what the student is waiting on; the query reads only open timed
| sittings, a handful at any instant.
*/
Schedule::job(new CloseTimedOutAttemptsJob)->everyMinute();

/*
| An order holding a coupon place with no receipt after 48 hours gives the place
| back (owner decision 2026-10-29). Hourly: the deadline is a day and a half
| coarse, and the query reads only pending manual orders that hold a place.
*/
Schedule::job(new ExpireUnpaidCouponOrdersJob)->hourly();

/*
| A reschedule request nobody answered stops holding its lesson (049).
|
| Every ten minutes, beside its sibling above: the deadline is the proposed hour
| or the lesson's own start, whichever comes first, so a nightly pass would leave
| a lesson un-askable about for most of a day after its Sunday went. The cost is
| one query over a table that holds only live requests. The guard against two
| copies is `RunsAlone` ON the job, never `->withoutOverlapping()` here.
*/
Schedule::job(new ExpireSessionRescheduleRequestsJob)->everyTenMinutes();

/*
| «حصّتك تبدأ بعد ساعة» (052).
|
| Every five minutes, and the number follows from what it is measuring: the
| lead time is a `platform_settings` row an operator tunes, so a pass that ran
| hourly would deliver a «one hour before» reminder up to an hour late — which
| is a message arriving as the lesson starts, and worse than none. The cost is
| one indexed query over a window that is empty most of the time.
|
| ⚠️ NO `->withoutOverlapping()` HERE, for the reason written above the sweep
| before it: it guards the dispatch and is released before a worker starts.
| The guard is `WithoutOverlapping` middleware ON the job, with `expireAfter()`
| beneath it.
*/
Schedule::job(new SendSessionRemindersJob)->everyFiveMinutes();

// Waiting units become earnings the moment their recording lands. Every fifteen
// minutes rather than hourly: this is a teacher watching an hour they taught sit
// uncounted, and the cost of asking is one indexed query over the backlog. A
// sweep rather than a listener because "the recording failed" is the ABSENCE of
// an event — nothing fires when a file never arrives, and that branch has to be
// noticed too.
Schedule::job(new ReleasePendingUnitsJob)->everyFifteenMinutes();

// Recordings stuck on "pending" get their ingest re-sent. Same fifteen minutes as
// the sweep directly above, which READS the result: slower here would mean a unit
// released an hour after its recording landed, and faster buys nothing.
//
// ⚠️ It exists because nothing re-sent the job at all. `giveUpOrRetry` wrote
// 'pending' and returned, and the only dispatcher was SessionCompleted — one
// event, one attempt. The cost was not a stuck badge: PackageCompletion holds a
// teacher's fee for any session whose recording is neither published nor failed.
Schedule::job(new RetryPendingRecordingsJob, 'maintenance')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

/*
| Assets the provider is still working on (019).
|
| ⚠️ THIS JOB EXISTED SINCE 004 AND WAS NEVER SCHEDULED, which was invisible while
| the only provider settled an asset inside the request that uploaded it — nothing
| ever reached `Processing` and stayed. A provider that transcodes on its own clock
| makes `Processing` a state something has to leave, and until this line nothing
| asked: a teacher's own upload would sit «قيد التجهيز» for ever.
|
| Every five minutes rather than fifteen, and that is the one number here with a
| person behind it: this is a teacher watching the video they just uploaded, not a
| background reconciliation. Its own queue, like every other sweep that walks the
| platform, so it never sits behind a mass delete's locks. `withoutOverlapping()`
| because a slow provider is exactly when two copies would walk the same rows.
*/
Schedule::job(new ReconcileAssetStatus, 'maintenance')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Windows whose days have run out get closed and their totals frozen. Daily and
// at :10 past four — clear of both bulk deletes at 03:30/03:45 and of the hourly
// session sweep at :20, because this one holds a transaction per teacher and has
// no business queueing behind a mass delete's locks. Daily rather than hourly:
// the boundary it acts on is a DATE, so running it twelve more times a day would
// find nothing eleven of them.
//
// On `maintenance`, never `default`, like the other two sweeps above it: it walks
// every teacher on the platform, and supervisor-1 kills a job at sixty seconds
// with `tries: 1` — the day the walk outgrew a minute it would be killed every
// night, silently — while sharing workers with a security alert and a charge.
Schedule::job(new CloseDueSettlementPeriodsJob, 'maintenance')->dailyAt('04:10');

/*
| ⚠️ EVERY BILLING SWEEP CARRIES `withoutOverlapping()` AND ITS OWN QUEUE.
|
| Overlap first: ChargeUnbilledDeliveriesJob runs every fifteen minutes, and one
| run that takes longer than its interval used to start a second copy over the
| same rows. The CHARGES stay safe — the ledger's unique index is what makes a
| replay harmless — but both copies re-walk the whole scan and both re-fetch a
| workspace per row, so the backlog that caused the overrun feeds itself. And a
| reconciliation overlapping itself writes two `credit_reconciliation_runs` rows
| for one night with different totals, after which "the last run" is a question
| with two answers.
|
| The queue second: none of these named one, so five sweeps that walk the whole
| platform shared the default queue with ChargeSeatsOnDelivery and every
| notification dispatch. A student's credits would be deducted behind a
| reconciliation — latency-sensitive work queued behind the least urgent work on
| the system, once a night, at exactly the hour nobody is watching.
*/

// Delivered sessions nobody charged. Every fifteen minutes, at :05 past the
// quarter so it trails ReleasePendingUnitsJob rather than racing it — both walk
// recently delivered sessions, and staggering keeps two sweeps off the same rows
// in the same second. Frequent for the same reason: what it repairs is a student
// who keeps booking on credits they have already spent, and every quarter hour of
// delay is another seat taken on money that was never deducted.
Schedule::job(new ChargeUnbilledDeliveriesJob, 'maintenance')
    ->cron('5,20,35,50 * * * *')
    ->withoutOverlapping();

// Balances that have owed for longer than the platform allows lose their ceiling
// (FR-040). Daily, because the boundary it acts on is measured in DAYS — running
// it hourly would ask the same question twenty-three more times for one answer —
// and at 04:25, clear of every sweep above so it never queues behind their locks.
// A sweep rather than a listener: falling behind is the absence of an event, and
// nothing fires on the fourteenth day of owing.
Schedule::job(new EvaluateCreditLimitsJob, 'maintenance')
    ->dailyAt('04:25')
    ->withoutOverlapping();

// Lots whose validity has run out. Before the reconciliation below, deliberately:
// an expiry moves a balance, and a sweep that checked the books first would
// report every lot it was about to write off as a discrepancy for one night.
// Switched off in practice — `validity_days` defaults to null, so this finds
// nothing until an operator sets one (Q-5).
Schedule::job(new ExpireCreditLotsJob, 'maintenance')
    ->dailyAt('04:35')
    ->withoutOverlapping();

/*
| Subscriptions whose month has run out, and the notice before it (011 · FR-027).
|
| 04:40 — after the lot expiry and BEFORE the reconciliation below, for the same
| reason the lots run there: this job writes zero-credit entries' worth of nothing
| but it does close enrolments, and a books check that ran first would read a
| half-swept night.
|
| Daily rather than hourly: `effective_ends_on` is a DATE, so nothing this job
| looks at can change more than once a day, and running it hourly would be
| twenty-three passes finding the same nothing.
*/
Schedule::job(new ExpireSubscriptionsJob, 'maintenance')
    ->dailyAt('04:40')
    ->withoutOverlapping();

/*
| ٠٣٥ — حجزُ رصيدٍ بقيَ معلَّقاً بعدَ أن انتهت حصّتُه.
|
| ⚠️ THE JOB CARRIES ITS OWN `WithoutOverlapping` MIDDLEWARE, so there is no
| `->withoutOverlapping()` here: the scheduler's lock wraps the PUSH, which for
| a queued job is a few milliseconds. The reason is written out in the class,
| beside the `expireAfter()` that is the half that actually matters.
|
| Every fifteen minutes rather than nightly, because what it repairs is a
| student's own available balance — a credit frozen against a lesson that
| finished this morning and is waiting until 04:45 to come back is a booking
| they were refused for no reason they can see.
*/
Schedule::job(new SweepStaleCreditHoldsJob, 'maintenance')->everyFifteenMinutes();

// Does the ledger still add up? Nightly, after every sweep that moves a balance,
// so what it reads is the settled state rather than a snapshot mid-write. Three
// GROUP BYs over the fastest-growing tables of this phase — which is exactly why
// it is a job and not the GET that reads its results.
Schedule::job(new ReconcileCreditBalancesJob, 'maintenance')
    ->dailyAt('04:45')
    ->withoutOverlapping();

// Credits nobody came back for (Q-8). Weekly, not nightly: the boundary is
// measured in MONTHS, and the notice is a courtesy — asking the same question
// every night for a year is how a courtesy becomes the reason someone turns
// notifications off. Sunday, clear of the nightly run above.
Schedule::job(new NotifyDormantBalancesJob, 'maintenance')
    ->weeklyOn(0, '05:00')
    ->withoutOverlapping();

/*
| The payment that succeeded and never told us (US2 · SC-004).
|
| Hourly, not nightly, and that is the one number here with a person behind it:
| what this repairs is a student who paid and is still blocked, so the ceiling on
| how long they stay blocked IS the interval. A nightly sweep would make "paid at
| 09:00" mean "reachable at 04:00 tomorrow".
|
| At :50, clear of the quarter-hour billing sweeps at :05/:20/:35 and of the
| hourly session sweep at :20 — this one calls out to every provider and then
| joins the two tables that grow with every sale, and has no business queueing
| behind a mass delete's locks.
|
| ⚠️ `withoutOverlapping()` HERE AND ALSO JOB MIDDLEWARE (`RunsAlone`) since
| maintenance runs two workers: the scheduler's lock guards only the push, so two
| queued copies would otherwise run side by side. The reason this line once gave
| for keeping it OFF the job still stands and is why the middleware carries
| `expireAfter()`: a middleware lock with no expiry, held by a worker killed at
| its timeout, would stop the sweep for ever, silently — the worst failure
| available to the thing whose entire job is noticing silence.
*/
Schedule::job(new ReconcilePaymentsJob, 'maintenance')
    ->hourlyAt(50)
    ->withoutOverlapping();

// Which questions students get wrong, recomputed (spec 008 · FR-014). Nightly
// at 05:15: clear of every sweep above and of the Sunday dormancy notice at
// 05:00, because this one holds a grouped scan per workspace over the two
// fastest-growing tables in the product. Daily rather than hourly — the screen
// it feeds is a teacher deciding whether a question is broken, and that decision
// does not change between breakfast and lunch.
Schedule::job(new RollUpQuestionStatsJob, 'maintenance')
    ->dailyAt('05:15')
    ->withoutOverlapping();

/*
| The deadline that has passed, written down (FR-051).
|
| 04:55, clear of the credit reconciliation at 04:45 and of the item-analysis
| rollup at 05:15 — this one walks every workspace's published assignments and
| has no business sharing a minute with a job that holds a transaction per
| teacher. Its own queue for the same reason every billing sweep has one.
|
| Daily, and never more often: the state it writes is "the deadline is gone",
| which becomes true once per assignment and never becomes false again. What it
| feeds is US7's unlock gate, which should find the night's verdicts already in
| place when the first student opens the app in the morning.
*/
Schedule::job(new MarkMissedSubmissionsJob, 'maintenance')
    ->dailyAt('04:55')
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Gamification (spec 009)
|--------------------------------------------------------------------------
|
| ⚠️ THREE OF THESE FOUR CARRY `->timezone($platformTimezone)` EXPLICITLY, and it is
| not decoration. The scheduler runs on `config/app.timezone`, which is UTC and
| stays UTC — stored timestamps are not being moved. What these three answer is a
| question about a QATARI CALENDAR EDGE: "Sunday dawn" and "the day is over".
| Without the timezone, the week seals three hours after the student's own week
| has already rolled over, and the daily boundary the cap is computed on and the
| boundary the board is built on drift apart.
|
| ReconcileGamificationJob deliberately does NOT carry one: it is bounded by
| `created_at >= :since`, so what hour it runs at means nothing.
*/

// The current week's boards, rebuilt from the ledger. Hourly at :35, clear of
// the payments reconciliation at :50 and the session sweep at :20 — it is a
// grouped scan over the fastest-growing table in the module.
Schedule::job(new RollUpLeaderboardsJob, 'maintenance')
    ->hourlyAt(35)
    ->timezone($platformTimezone)
    ->withoutOverlapping();

// The week that ended, sealed. 00:10 Sunday Doha: ten minutes past the boundary,
// so every award of the closing week has certainly landed.
Schedule::job(new CloseLeaderboardWeekJob, 'maintenance')
    ->weeklyOn(0, '00:10')
    ->timezone($platformTimezone)
    ->withoutOverlapping();

// Retention on the derived table (FR-026). 03:15, ahead of the notification
// prune at 03:30 and far from every rollup — two bulk deletes on one minute is
// a lock contention nobody planned for.
Schedule::job(new PruneOldLeaderboardsJob, 'maintenance')
    ->dailyAt('03:15')
    ->timezone($platformTimezone)
    ->withoutOverlapping();

// Does the aggregate still equal the sum of its entries? Bounded by movement,
// never a full sweep. 04:20, between the billing reconciliations.
Schedule::job(new ReconcileGamificationJob, 'maintenance')
    ->dailyAt('04:20')
    ->withoutOverlapping();

/*
| Spec 013 — the data-rights sweeps.
|
| ⚠️ THE STALLED SWEEP IS THE ONLY RETRY `FulfilDataRequestJob` HAS. That job runs
| with `tries: 1` because a retried job would re-enter a request already marked
| `processing` and be refused by its own claim — so a worker killed mid-export (a
| deploy, an OOM, a restart) leaves the request `processing` for ever, `due_at`
| passes, the legal deadline is missed and nothing is broken enough to log. The
| `recording_status = 'ingesting'` family exactly.
|
| Every ten minutes, which is a cadence nothing else in this file uses: the
| five-, fifteen- and hourly slots are taken, and a sweep sharing a minute with a
| bulk delete waits behind its locks for the one thing that is measured in days.
*/
Schedule::job(new RetryStalledDataRequestsJob, 'maintenance')
    ->everyTenMinutes()
    ->withoutOverlapping();

/*
| The archives whose links have expired (FR-018).
|
| 05:35 — clear of the 03:30/03:45 bulk deletes, of the 04:xx billing closes and
| of the 05:15 rollup. This one touches the DISK rather than a hot table, so it is
| kept away from the window where a slow filesystem would hold a worker that
| something else is queued behind.
*/
Schedule::job(new PruneExpiredExportsJob, 'maintenance')
    ->dailyAt('05:35')
    ->timezone($platformTimezone)
    ->withoutOverlapping();

/*
| Everything whose declared retention has run out (FR-028 … FR-031).
|
| 03:30 — the slot `PruneOldNotificationsJob` used to hold, and this job is what
| replaced it: that one read `config('notifications.retention_days')`, a SECOND
| owner of a duration `data_categories` already held, so what an operator
| shortened from the panel was not what deleted. Nightly and off-peak because it
| is a bulk delete across seven tables and nothing depends on it having finished
| by any particular hour.
|
| ⚠️ NO `->withoutOverlapping()` HERE, AND THAT IS THE ONE DEPARTURE FROM EVERY
| OTHER LINE IN THIS FILE. The scheduler's lock wraps `dispatchToQueue()` — for a
| queued job, a few milliseconds around the push, released long before the worker
| starts — so a sweep still walking at midnight would happily run beside tonight's.
| The guard is job middleware with an explicit `expireAfter()`, and the reason for
| each half is written on the job.
*/
Schedule::job(new RunRetentionSweepJob, 'compliance')->dailyAt('03:30');

/*
| Each account keeps its newest N anonymised sign-ins (038 · FR-004).
|
| ⛔ AFTER THE SWEEP, AND THE ORDER IS REQUIRED RATHER THAN PREFERRED. This job's
| candidate is a row that has ALREADY been anonymised (`ip_hash IS NULL`) and has
| passed an age floor — and anonymisation is what the 03:30 sweep does. Scheduled
| before it, the job would work on yesterday's candidate set every night, for ever,
| with nothing failing.
|
| ⚠️ AND IT IS NOT A SECOND PASS INSIDE THE SWEEP. Its deletions have no category,
| so `retention_sweep_runs` could only record them as somebody else's — SIXTEEN
| live categories carry `Delete` with a retention, so `rows_deleted` is no emptier
| a bucket than `rows_anonymised`. `TransferDataOwnershipJob` below is the shipped
| template for a module-owned sweep on this queue.
|
| ⚠️ NO `->withoutOverlapping()` HERE EITHER, for the reason written above the
| sweep: the scheduler's lock guards the dispatch, not the run. The job carries
| `WithoutOverlapping` with an `expireAfter()` as middleware.
|
| ⚠️ 04:15 is clear of :05/:20/:35/:50, where the quarter-hourly billing sweeps sit.
*/
Schedule::job(new EnforceAuthSessionCapJob, 'compliance')->dailyAt('04:15');

/*
| A student who turned eighteen owns their own data (FR-009).
|
| ⚠️ `->timezone($platformTimezone)` BECAUSE A BIRTHDAY IS A CALENDAR QUESTION, not a
| moment. On UTC the sweep runs at 09:05 Doha, so somebody whose eighteenth
| birthday is today is told about it after most of that day has gone — and the
| boundary the job compares against and the boundary the student lives in are two
| different days for three hours out of every twenty-four.
|
| 06:25 Doha, which the crontab renders as 03:25 UTC — BEFORE the retention sweep
| at 03:30 and before every 04:xx close, and stated that way round because a
| comment claiming "after everything above" would be read against a line that says
| the opposite. It does not need to be after any of them: it walks one indexed
| predicate over `student_profiles` and touches no table any of those write. It is
| kept off :05/:20/:35/:50 UTC, where the quarter-hourly billing sweeps sit.
*/
Schedule::job(new TransferDataOwnershipJob, 'compliance')
    ->dailyAt('06:25')
    ->timezone($platformTimezone);

/*
| The cumulative report card for the month that has just ended (010 · FR-036).
|
| ⚠️ MONTHLY AND FOR LAST MONTH, and the period is passed in rather than derived
| inside the job. A job that computed "the current month" would be unrunnable for
| any other period — no backfill, no re-run of a month whose queue was down, and
| no way to test a term boundary except by moving the clock. The dates are the
| job's only two arguments for that reason.
|
| ⚠️ AND IT RUNS ON THE 2nd, NOT THE 1st. A session taught on the last evening of
| the month is marked, and its attendance confirmed, by jobs that run in the
| hours after it — so a build at midnight reads a month that is not finished
| settling and publishes a card missing its last day. Nothing recomputes a
| published card, so that omission would be permanent.
|
| 05:40 Doha: after the 03:30 retention sweep and clear of the quarter-hourly
| billing sweeps on :05/:20/:35/:50 UTC.
*/
Schedule::call(function () use ($platformTimezone): void {
    $lastMonth = now($platformTimezone)->subMonthNoOverflow();

    BuildReportCardsJob::dispatch(
        $lastMonth->copy()->startOfMonth()->toDateString(),
        $lastMonth->copy()->endOfMonth()->toDateString(),
    );
})
    ->monthlyOn(2, '05:40')
    ->timezone($platformTimezone)
    ->name('build-report-cards')
    ->withoutOverlapping();

/*
| The platform's own numbers, rolled up once a night (spec 011 · FR-044).
|
| 05:30 Doha: after the item-analysis rollup at 05:15 and clear of the report-card
| build at 05:40. Late in the sweep order deliberately — it counts what every job
| before it has finished writing, so a run at midnight would report a day that is
| still settling.
|
| ⚠️ IT ROLLS UP TODAY, NOT YESTERDAY. Every scalar it stores is a STOCK («how
| many students are active»), not a flow, so the answer belongs to the day it was
| measured on; the two flow metrics read the day's own window and are simply
| complete by this hour. Re-running it rewrites the same four key columns, so a
| manual re-run after a fix costs nothing.
*/
Schedule::job(new RollUpPlatformMetricsJob, 'maintenance')
    ->dailyAt('05:30')
    ->timezone($platformTimezone)
    ->withoutOverlapping();

/*
| And the copies that go out to whoever subscribed (FR-045).
|
| 06:00, half an hour after the rollup that fills the rows it reads — a report
| sent before the numbers are written is a report of yesterday, silently. Daily,
| because the CADENCE lives on each subscription row: a weekly and a monthly
| subscriber are both served by one pass that asks each row whether it is due.
*/
Schedule::job(new SendScheduledReportsJob, 'maintenance')
    ->dailyAt('06:00')
    ->timezone($platformTimezone)
    ->withoutOverlapping();

// «معدّل الاستجابة» on the public teacher page — the share of waiting students
// the teacher's side answered within a day, over 90 days. A daily figure, so
// once a day.
// No platform zone: the window is «the last 90 days» from now, not a calendar day.
Schedule::job(new SyncResponseRatesJob, 'maintenance')
    ->dailyAt('02:10')
    ->withoutOverlapping();

// Spec 039 — finish a whiteboard copy or deletion whose job died.
Schedule::job(new SweepWhiteboardJob, 'maintenance')->everyFiveMinutes();

// A board's files no page names any more, on boards idle two days (owner, 2026-12-09:
// 100 MB of files per board, so what is unused must stop counting).
Schedule::job(new PruneBoardFilesJob, 'maintenance')->dailyAt('03:05');

// Chat pictures never sent and product files no product names any more, a day old.
Schedule::job(new PruneUnusedUploadsJob, 'maintenance')->dailyAt('03:15');

// Spec 041 · SC-007 — a school-book file no row names (an hour old), and panel
// uploads a form never submitted (a day old). `onOneServer()`: the files sit on
// one server's private disk, and two schedulers would list them twice.
Schedule::job(new PruneOrphanSchoolBookFiles, 'maintenance')->dailyAt('03:25')->onOneServer();
