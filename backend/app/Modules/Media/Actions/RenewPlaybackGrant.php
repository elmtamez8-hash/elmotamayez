<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Courses\Models\Lesson;
use App\Modules\Learning\Models\Enrollment;
use App\Modules\Learning\Models\LessonProgress;
use App\Modules\Media\Events\PlaybackSustained;
use App\Modules\Media\Models\PlaybackGrant;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Actions\Action;
use App\Shared\Scopes\WorkspaceScope;
use Carbon\CarbonInterface;
use DomainException;

/**
 * Extends a grant, and records where the viewer has got to.
 *
 * Called by the watermark component, which is the design's load-bearing detail:
 * the overlay is not merely watched for, it is the thing that keeps playback
 * alive. Remove it from the DOM and renewal stops, the grant lapses, and the
 * next range request is refused — the decision sits on the server, where it
 * cannot be edited away.
 *
 * Position is saved on the same call rather than a separate endpoint: the call
 * already happens once a minute, and a second one at the same cadence would
 * double the traffic for nothing.
 */
class RenewPlaybackGrant extends Action
{
    /**
     * @throws DomainException when the grant has been renewed too many times
     */
    public function handle(PlaybackGrant $grant, ?int $positionSeconds = null): PlaybackGrant
    {
        $max = (int) PlatformSettings::get('media.max_renewals', 480);

        if ($grant->renewed_count >= $max) {
            // Bounds a single viewing session. Without it, one grant kept warm by
            // a script never expires.
            throw new DomainException('انتهت مدة جلسة المشاهدة. أعد فتح الدرس.');
        }

        /*
        | ⛔ A RENEWAL RE-ASKS THE LESSON'S DOOR (security scan 2026-10-10, F22).
        | It asked ownership and expiry only, and nothing but deleting the asset
        | revokes a grant — so a refunded or cancelled student kept streaming for up
        | to 480 renewals (~40 hours). Only a LESSON's file has that door; a store
        | product's grant answers to its own purchase.
        */
        $lesson = null;

        if ($grant->asset->owner_type === Lesson::class) {
            $lesson = Lesson::query()->withoutGlobalScope(WorkspaceScope::class)->find($grant->asset->owner_id);
            $viewer = $grant->user;

            if ($lesson === null || ! app(IssuePlaybackGrant::class)->mayWatch($lesson, $viewer)) {
                $grant->forceFill(['revoked_at' => now()])->save();

                throw new DomainException('لم يعد لديك وصول إلى هذا الدرس.');
            }
        }

        $ttl = (int) PlatformSettings::get('media.grant_ttl_seconds', 300);

        // Read BEFORE the write below moves it: the previous renewal is one edge
        // of the interval this call covers, and the crossing is judged on it.
        $previousSeenAt = $grant->last_seen_at ?? $grant->created_at;

        $grant->forceFill([
            'expires_at' => now()->addSeconds($ttl),
            'renewed_count' => $grant->renewed_count + 1,
            'last_seen_at' => now(),
        ])->save();

        if ($positionSeconds !== null && $lesson !== null) {
            $this->rememberPosition($grant, $lesson, $positionSeconds);
        }

        $this->announceIfSustained($grant, $previousSeenAt);

        return $grant;
    }

    /**
     * Says «this viewing counts as watched» — once per grant, on the renewal that
     * crosses the line.
     *
     * ⚠️ THE CLOCK IS OURS. The age is `now − created_at` of a row this server
     * wrote, so reaching it takes real time with the watermark renewing; the
     * `position_seconds` beside it is whatever the client typed and is never
     * read here. `renewed_count` is not a clock either — nothing enforces a
     * minimum gap between renewals, so a script could run it to any number in a
     * second.
     *
     * The window is (previous renewal, this renewal], so exactly one renewal of
     * a grant can satisfy it however irregular the loop is — a viewer with the
     * page open for two hours announces once, not once a minute. A second grant
     * (the page reopened) may announce again; the listener's own write is
     * conditional, which is what makes the fact once per PERSON.
     */
    private function announceIfSustained(PlaybackGrant $grant, ?CarbonInterface $previousSeenAt): void
    {
        if ($previousSeenAt === null) {
            return;
        }

        $threshold = $this->watchedAfterSeconds($grant->asset->duration_seconds);
        $issuedAt = $grant->created_at;

        if ($issuedAt === null) {
            return;
        }

        $before = $issuedAt->diffInSeconds($previousSeenAt, true);
        $now = $issuedAt->diffInSeconds(now(), true);

        if ($before < $threshold && $now >= $threshold) {
            PlaybackSustained::dispatch((int) $grant->media_asset_id, (int) $grant->user_id);
        }
    }

    private function watchedAfterSeconds(?int $durationSeconds): int
    {
        if ($durationSeconds !== null && $durationSeconds > 0) {
            $share = (float) PlatformSettings::get('media.watched_share', 0.5);

            return max(1, (int) ceil($durationSeconds * $share));
        }

        return max(1, (int) PlatformSettings::get('media.watched_fallback_seconds', 600));
    }

    /**
     * Best-effort: a viewer with no enrolment row (a teacher previewing their own
     * lesson, a free lesson) simply has no position to remember, and that is not
     * an error worth failing the renewal over.
     */
    private function rememberPosition(PlaybackGrant $grant, Lesson $lesson, int $positionSeconds): void
    {
        // Only a LESSON's file has a lesson to remember a place in — a store
        // product's `owner_id` is a `store_items.id`, and read as a lesson id it
        // wrote a position onto whichever lesson shared that number. The caller
        // passes the lesson the door above just loaded, and only for a lesson.
        $lessonId = (int) $lesson->getKey();

        /*
        | The lesson's course is already in hand, so this is a point lookup on the
        | (workspace, course, student) unique index — once a minute per watching
        | student. It used to rediscover the course through a nested EXISTS on
        | `course.lessons`. The door above has just admitted this viewer to this
        | lesson, so the position is remembered wherever they may watch.
        */
        $enrollment = Enrollment::withoutWorkspaceScope()
            ->where('student_user_id', $grant->user_id)
            ->where('workspace_id', $grant->workspace_id)
            ->where('course_id', $lesson->course_id)
            ->first();

        if ($enrollment === null) {
            return;
        }

        // Created, not merely updated: the first minute of the first viewing is
        // exactly when there is no progress row yet, so an update-only write
        // remembered nothing for every viewer who had not already finished
        // something in the lesson.
        LessonProgress::withoutWorkspaceScope()->updateOrCreate(
            [
                'enrollment_id' => $enrollment->getKey(),
                'lesson_id' => $lessonId,
            ],
            [
                'workspace_id' => $enrollment->workspace_id,
                'last_position_seconds' => max(0, $positionSeconds),
            ],
        );
    }
}
