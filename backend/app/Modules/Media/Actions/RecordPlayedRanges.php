<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Courses\Models\Lesson;
use App\Modules\Media\Enums\MediaRole;
use App\Modules\Media\Events\PlaybackSustained;
use App\Modules\Media\Models\PlaybackGrant;
use App\Modules\Media\Models\RecordingView;
use App\Modules\Tenancy\Support\PlatformSettings;
use App\Shared\Actions\Action;
use App\Shared\Contracts\SessionAttendanceDirectory;
use Throwable;

/**
 * How much of a session's recording one person has really played (spec 042).
 *
 * The browser reports `HTMLMediaElement.played` — the stretches it actually
 * rendered, so a seek, a pause and a replay add nothing. It is a client's word,
 * so the server holds it to a TIME BUDGET: the total may not grow faster than
 * double speed allows since the last accepted report.
 *
 * ⚠️ `budget_from` ADVANCES BY WHAT WAS SPENT, NEVER TO «NOW». Advanced to now,
 * the fixed slack is handed out again on every request, and sixty requests in a
 * second forge a quarter of an hour; and two honest devices starve each other.
 * A report over budget is refused whole and WRITES NOTHING — nothing is lost,
 * because the browser sends its whole set every time.
 *
 * ponytail: a forger still needs an eighth of the recording's length in real
 * time. Accepted — no money stands behind the mark.
 *
 * ⛔ NEVER THROWS. It runs inside the renewal, and a renewal that fails pauses
 * the lesson: a fault in counting may not stop a student from watching.
 */
class RecordPlayedRanges extends Action
{
    private const MAX_RANGES = 200;

    private const MAX_SPEED = 2;

    private const SLACK_SECONDS = 15;

    public function __construct(private readonly SessionAttendanceDirectory $attendance) {}

    /**
     * @param  mixed  $played  what a renewal reported, unvalidated on purpose; null
     *                         when the player is only opening and nothing is reported
     * @return array{state: string, deadline_at: string|null, watched_seconds: int, required_seconds: int}|null
     */
    public function handle(PlaybackGrant $grant, mixed $played = null): ?array
    {
        try {
            return $this->record($grant, $played);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return array{state: string, deadline_at: string|null, watched_seconds: int, required_seconds: int}|null */
    private function record(PlaybackGrant $grant, mixed $played): ?array
    {
        $asset = $grant->asset;

        // The recording itself: the primary file of a session's lesson. Never an
        // attachment beside it, and never any other video in the product.
        if ($asset->owner_type !== Lesson::class || $asset->role !== MediaRole::Primary) {
            return null;
        }

        $sessionId = Lesson::withoutWorkspaceScope()->whereKey($asset->owner_id)->value('class_session_id');

        if ($sessionId === null) {
            return null;
        }

        $view = RecordingView::query()
            ->where('media_asset_id', $asset->getKey())
            ->where('user_id', $grant->user_id)
            ->first();

        $required = $this->requiredSeconds($asset->duration_seconds);
        $before = $view === null ? 0 : $view->covered_seconds;
        $covered = $played === null ? $before : $this->accept($grant, $view, $played, $asset->duration_seconds);

        $offer = $this->attendance->makeUpFor($grant->user, (int) $sessionId);

        if ($played !== null && $covered >= $required
            && ($before < $required || ($offer !== null && ! $offer->counted))) {
            PlaybackSustained::dispatch((int) $asset->getKey(), (int) $grant->user_id, now());
        }

        return $offer === null ? null : [
            'state' => $offer->counted ? 'counted' : 'open',
            'deadline_at' => $offer->deadlineAt?->toIso8601String(),
            'watched_seconds' => $covered,
            'required_seconds' => $required,
        ];
    }

    /** The total after this report — unchanged when the report adds nothing or is refused. */
    private function accept(PlaybackGrant $grant, ?RecordingView $view, mixed $played, ?int $duration): int
    {
        $before = $view === null ? 0 : $view->covered_seconds;
        $ranges = self::merge([...($view === null ? [] : $view->ranges), ...self::clean($played, $duration)]);
        $covered = array_sum(array_map(static fn (array $range): int => $range[1] - $range[0], $ranges));
        $growth = $covered - $before;

        if ($growth <= 0) {
            return $before;
        }

        $start = $grant->created_at ?? now();

        if ($view?->budget_from !== null && $view->budget_from->greaterThan($start)) {
            $start = $view->budget_from;
        }

        if ($growth > $start->diffInSeconds(now()) * self::MAX_SPEED + self::SLACK_SECONDS) {
            return $before;
        }

        if ($view === null) {
            RecordingView::query()->insertOrIgnore([
                'workspace_id' => $grant->workspace_id,
                'media_asset_id' => $grant->media_asset_id,
                'user_id' => $grant->user_id,
                'ranges' => '[]',
                'covered_seconds' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The total only ever grows, so it is its own version number. Another
        // device got here first ⇒ nothing is written and the next report, which
        // carries the same stretches again, settles it.
        $written = RecordingView::query()
            ->where('media_asset_id', $grant->media_asset_id)
            ->where('user_id', $grant->user_id)
            ->where('covered_seconds', $before)
            ->update([
                'ranges' => json_encode($ranges, JSON_THROW_ON_ERROR),
                'covered_seconds' => $covered,
                'budget_from' => $start->copy()->addSeconds((int) ceil($growth / self::MAX_SPEED)),
            ]);

        return $written > 0 ? $covered : $before;
    }

    /**
     * Whole seconds inside the recording; anything that is not a stretch of time
     * is dropped in silence, because refusing it would refuse the renewal.
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function clean(mixed $played, ?int $duration): array
    {
        if (! is_array($played)) {
            return [];
        }

        $limit = $duration !== null && $duration > 0 ? $duration : 86_400;
        $ranges = [];

        foreach (array_slice($played, 0, self::MAX_RANGES) as $pair) {
            if (! is_array($pair) || ! is_numeric($pair[0] ?? null) || ! is_numeric($pair[1] ?? null)) {
                continue;
            }

            $start = (int) round(max(0.0, min((float) $pair[0], (float) $limit)));
            $end = (int) round(max(0.0, min((float) $pair[1], (float) $limit)));

            if ($end > $start) {
                $ranges[] = [$start, $end];
            }
        }

        return $ranges;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function merge(array $ranges): array
    {
        sort($ranges);
        $merged = [];

        foreach ($ranges as [$start, $end]) {
            $last = array_key_last($merged);

            if ($last !== null && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        if (count($merged) > self::MAX_RANGES) {
            usort($merged, static fn (array $a, array $b): int => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
            $merged = array_slice($merged, 0, self::MAX_RANGES);
            sort($merged);
        }

        return $merged;
    }

    private function requiredSeconds(?int $durationSeconds): int
    {
        if ($durationSeconds !== null && $durationSeconds > 0) {
            return max(1, (int) ceil($durationSeconds * (float) PlatformSettings::get('media.watched_share', 0.25)));
        }

        return max(1, (int) PlatformSettings::get('media.watched_fallback_seconds', 600));
    }
}
