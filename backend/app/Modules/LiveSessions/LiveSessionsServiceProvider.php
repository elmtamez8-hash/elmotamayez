<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions;

use App\Modules\Compliance\Events\TeacherOffboardingCompleted;
use App\Modules\Learning\Events\CohortMembershipOpened;
use App\Modules\LiveSessions\Contracts\BroadcastProviderInterface;
use App\Modules\LiveSessions\Events\AttendanceConfirmed;
use App\Modules\LiveSessions\Events\AttendanceMadeUp;
use App\Modules\LiveSessions\Events\AttendanceOverridden;
use App\Modules\LiveSessions\Events\SessionCancelled;
use App\Modules\LiveSessions\Events\SessionCompleted;
use App\Modules\LiveSessions\Events\SessionsAssignedToCohort;
use App\Modules\LiveSessions\Events\SessionScheduled;
use App\Modules\LiveSessions\Jobs\IngestSessionRecordingJob;
use App\Modules\LiveSessions\Listeners\ArchiveExpiredRecordingLessons;
use App\Modules\LiveSessions\Listeners\BookSubscribersOnScheduled;
use App\Modules\LiveSessions\Listeners\ExpireRequestsOnTeacherDeparture;
use App\Modules\LiveSessions\Listeners\MakeUpOnFileDownload;
use App\Modules\LiveSessions\Listeners\NotifySeatHolders;
use App\Modules\LiveSessions\Listeners\PublishRecordingAsLesson;
use App\Modules\LiveSessions\Listeners\RecordWatchedOnSustainedPlayback;
use App\Modules\LiveSessions\Listeners\ReleaseSeatsOnSubscriptionEnd;
use App\Modules\LiveSessions\Listeners\ReleaseSeatsOnTransfer;
use App\Modules\LiveSessions\Listeners\SendAbsenceAlerts;
use App\Modules\LiveSessions\Listeners\SendAttendanceCorrection;
use App\Modules\LiveSessions\Listeners\UpdateTeacherCounters;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\LiveSessions\Models\FreezePeriod;
use App\Modules\LiveSessions\Models\PrivateSessionRequest;
use App\Modules\LiveSessions\Models\SessionBooking;
use App\Modules\LiveSessions\Models\SessionRescheduleRequest;
use App\Modules\LiveSessions\Policies\AttendancePolicy;
use App\Modules\LiveSessions\Policies\ClassSessionPolicy;
use App\Modules\LiveSessions\Policies\FreezePeriodPolicy;
use App\Modules\LiveSessions\Policies\PrivateSessionRequestPolicy;
use App\Modules\LiveSessions\Policies\SessionBookingPolicy;
use App\Modules\LiveSessions\Policies\SessionRescheduleRequestPolicy;
use App\Modules\LiveSessions\Providers\LiveKitBroadcastProvider;
use App\Modules\LiveSessions\Providers\NullBroadcastProvider;
use App\Modules\LiveSessions\Support\BroadcastProviderResolver;
use App\Modules\LiveSessions\Support\EloquentCohortScheduleDirectory;
use App\Modules\LiveSessions\Support\EloquentFreezeDirectory;
use App\Modules\LiveSessions\Support\EloquentSessionAttendanceDirectory;
use App\Modules\LiveSessions\Support\EloquentSessionCourseDirectory;
use App\Modules\LiveSessions\Support\LiveSessionsPersonalData;
use App\Modules\LiveSessions\Support\SessionSettings;
use App\Modules\Media\Events\AssetDownloaded;
use App\Modules\Media\Events\MediaAssetReady;
use App\Modules\Media\Events\MediaAssetsExpired;
use App\Modules\Media\Events\PlaybackSustained;
use App\Modules\Payments\Events\SubscriptionEnded;
use App\Shared\Contracts\CohortScheduleDirectory;
use App\Shared\Contracts\FreezeDirectory;
use App\Shared\Contracts\SessionAttendanceDirectory;
use App\Shared\Contracts\SessionCourseDirectory;
use App\Shared\Events\CourseAccessEnded;
use App\Shared\Events\CourseAccessShortened;
use App\Shared\Events\CourseAccessWithdrawn;
use App\Shared\Modules\Module;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

class LiveSessionsServiceProvider extends Module
{
    protected string $name = 'LiveSessions';

    public function register(): void
    {
        parent::register();

        /*
        | Spec 013 — this module's half of the data-rights contract.
        |
        | ⚠️ ONE TAGGED LINE, and `Compliance` names no table of ours. It resolves
        | the tag and walks whatever registered itself — the same shape as 003's
        | `notification.channels`, and the reason a requirement crossing thirteen
        | schemas does not violate Constitution III.
        */
        $this->app->tag([LiveSessionsPersonalData::class], 'compliance.personal_data');

        /*
         * The inversion point. Adding a commercial broadcast provider is a file
         * in Providers/ and a case here — nothing in Actions/, Models/ or the
         * frontend changes. Same shape as MediaProviderInterface (004) and
         * PaymentProviderInterface, both of which shipped with one implementation.
         *
         * Attendance deliberately does not pass through this interface at all
         * (research §R3), which is why the whole of user story 3 is buildable and
         * provable before any contract is signed.
         */
        $this->app->bind(
            BroadcastProviderInterface::class,
            fn (): BroadcastProviderInterface => ($this->providerFactories()[(string) config('sessions.provider')]
                // Unchanged on purpose. The test environment stays on the provider
                // that needs no account and no network (FR-017).
                ?? $this->providerFactories()['null'])(),
        );

        /*
         * The provider a session's room actually belongs to, beside the binding
         * rather than instead of it.
         *
         * `class_sessions.broadcast_provider` was written since 017 and read by
         * nothing — the same shape of defect 019 found in `media_assets.provider`,
         * one module over. The map is given to the resolver rather than held by it,
         * so this file stays the only one in LiveSessions that names a provider.
         */
        $this->app->singleton(
            BroadcastProviderResolver::class,
            fn (): BroadcastProviderResolver => new BroadcastProviderResolver(
                $this->app,
                $this->providerFactories(),
            ),
        );

        // LiveSessions owns the booking; Media asks through the interface rather
        // than reaching into these models. Same binding shape as Learning's
        // EnrollmentDirectory.
        $this->app->bind(SessionAttendanceDirectory::class, EloquentSessionAttendanceDirectory::class);

        // Media's asset policy scopes a recording still owned by its session
        // (spec 010 · FR-005) and needs the session's course to do it.
        $this->app->bind(SessionCourseDirectory::class, EloquentSessionCourseDirectory::class);

        // The other direction of the same wall: Learning's group picker has to
        // say when each group meets, and the session is ours.
        $this->app->bind(CohortScheduleDirectory::class, EloquentCohortScheduleDirectory::class);

        // Spec 009 — a streak must not break over a holiday this module declared.
        // Gamification asks through the contract; the freeze period stays here.
        $this->app->bind(FreezeDirectory::class, EloquentFreezeDirectory::class);
    }

    /**
     * Every broadcast provider this deployment can speak to.
     *
     * Closures rather than class names: LiveKit's adapter is constructed BY HAND
     * because its two service clients are nullable constructor arguments and the
     * container would helpfully build both — which is exactly the laziness the
     * adapter is written to keep (SC-006).
     *
     * @return array<string, callable(): BroadcastProviderInterface>
     */
    private function providerFactories(): array
    {
        return [
            'livekit' => fn (): BroadcastProviderInterface => new LiveKitBroadcastProvider(
                $this->app->make(SessionSettings::class),
            ),
            'null' => fn (): BroadcastProviderInterface => $this->app->make(NullBroadcastProvider::class),
        ];
    }

    public function boot(): void
    {
        parent::boot();

        Gate::policy(ClassSession::class, ClassSessionPolicy::class);
        Gate::policy(SessionBooking::class, SessionBookingPolicy::class);
        Gate::policy(Attendance::class, AttendancePolicy::class);
        Gate::policy(FreezePeriod::class, FreezePeriodPolicy::class);
        /*
        | ⚠️ REGISTERED EXPLICITLY, LIKE EVERY POLICY ABOVE IT. Laravel's guesser
        | fails OPEN into «no policy applies» when it cannot find one, so an
        | unregistered policy is not a denied request — it is an allowed one, and
        | a deny-only test passes just as well against a `Gate::policy()` line
        | that was never written.
        */
        Gate::policy(PrivateSessionRequest::class, PrivateSessionRequestPolicy::class);
        Gate::policy(SessionRescheduleRequest::class, SessionRescheduleRequestPolicy::class);

        // A departing teacher answers nobody (023 · FR-026). Heard rather than
        // called: Compliance announces the exit and every module claims the part
        // of it that is theirs.
        Event::listen(TeacherOffboardingCompleted::class, ExpireRequestsOnTeacherDeparture::class);

        // Cross-module integration is by event, never by calling into another
        // module's actions (Constitution III). Marketplace owns teacher_profiles;
        // this module only announces that a session ended.
        Event::listen(SessionCompleted::class, UpdateTeacherCounters::class);

        // Media announces a ready asset; this module decides that one of them is
        // a session recording and publishes it. Media knows nothing about
        // sessions, which is what Constitution III asks for.
        Event::listen(MediaAssetReady::class, PublishRecordingAsLesson::class);

        // The mirror image, and the one FR-031ب insists on: a recording whose
        // retention ran out has to LEAVE the course tree, or the lesson it became
        // stays in every enrolled student's denominator with no video behind it —
        // 100% unreachable, no certificate, permanently (spec 013).
        Event::listen(MediaAssetsExpired::class, ArchiveExpiredRecordingLessons::class);

        // Media says «they played enough of it»; this module decides that
        // the file was a session's recording and notes it on the register. It never
        // moves money.
        // Since 042 it also lifts an absence, and so does taking the session's file.
        Event::listen(PlaybackSustained::class, RecordWatchedOnSustainedPlayback::class);
        Event::listen(AssetDownloaded::class, MakeUpOnFileDownload::class);

        // A seat that will not be honoured is explained to the person who took
        // it — whether the teacher called the session off or a freeze suspended
        // it (FR-006 · FR-040).
        Event::listen(SessionCancelled::class, NotifySeatHolders::class);

        /*
        | A student who moved to another group of the same course gives up the
        | seats they held in the one they left (FR-030 · R16). Learning announces
        | the move and knows nothing about a seat; releasing one is
        | `CancelBooking`'s job, on this side of the wall.
        */
        Event::listen(CohortMembershipOpened::class, ReleaseSeatsOnTransfer::class);

        /*
        | Spec 027 · FR-045 — a subscription that ended gives its future seats
        | back. Nothing did this before: expiry closed the enrolments and
        | cancellation reversed the money, and both left the bookings standing —
        | so the student was charged a credit for each remaining seat at delivery,
        | past the floor, for sessions they were already locked out of.
        |
        | Payments announces that it ended and knows nothing about a seat;
        | releasing one is `CancelBooking`'s job, on this side of the wall.
        */
        Event::listen(SubscriptionEnded::class, ReleaseSeatsOnSubscriptionEnd::class);
        // A reversed course order ends the same future seats (owner decision 2026-09-23).
        Event::listen(CourseAccessWithdrawn::class, ReleaseSeatsOnSubscriptionEnd::class);
        Event::listen(CourseAccessEnded::class, ReleaseSeatsOnSubscriptionEnd::class);
        // A lifted freeze moved a running subscription's end earlier: the seats
        // past it go now, not at the nightly sweep (owner decision 2026-09-25).
        Event::listen(CourseAccessShortened::class, ReleaseSeatsOnSubscriptionEnd::class);

        /*
        | Spec 027 · FR-040 — a subscriber's seat is taken for lessons that did
        | not exist when they paid. TWO events and one listener, because a session
        | joins a group by two roads: created with a `cohort_id` (SessionScheduled)
        | or attached afterwards by a bulk UPDATE that fires no model events at all
        | (SessionsAssignedToCohort). Wiring only the first is a feature that works
        | on one path and is silent on the other — and silence here means the
        | subscriber who already paid simply never appears in the room.
        |
        | Registered `Class@method` rather than as two listener classes: they share
        | the whole decision and differ only in how they enumerate, so two classes
        | would be two places to change the rule and one place to forget.
        */
        Event::listen(SessionScheduled::class, BookSubscribersOnScheduled::class.'@handleScheduled');
        Event::listen(SessionsAssignedToCohort::class, BookSubscribersOnScheduled::class.'@handleAssigned');

        // A report already in a guardian's hands is corrected rather than left
        // standing (FR-037).
        Event::listen(AttendanceOverridden::class, SendAttendanceCorrection::class);
        Event::listen(AttendanceMadeUp::class, SendAttendanceCorrection::class.'@handleMadeUp');

        // The instant absence alert — the register is final, and a student
        // marked absent is told now, with their guardians, rather than after
        // the report's delay. Heard on the confirmation ONLY: an override
        // afterwards is the report's correction, not a second alert.
        Event::listen(AttendanceConfirmed::class, SendAbsenceAlerts::class);

        // Ingest starts when the session closes, not when the room does: the
        // provider needs the session over before it has anything to hand back.
        Event::listen(SessionCompleted::class, function (SessionCompleted $event): void {
            IngestSessionRecordingJob::dispatch((int) $event->session->getKey());
        });
    }
}
