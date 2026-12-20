<?php

declare(strict_types=1);

namespace App\Modules\LiveSessions\Listeners;

use App\Models\User;
use App\Modules\Courses\Enums\LessonType;
use App\Modules\Courses\Models\Lesson;
use App\Modules\LiveSessions\Actions\MakeUpAttendance;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Models\ClassSession;
use App\Modules\Media\Events\AssetDownloaded;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

/**
 * Taking the session's file makes up a missed session (spec 042).
 *
 * «The session's file» hangs on a lesson that IS the session (its recording, or
 * the item the teacher placed for it) or one released by it. `owner_type` is
 * asked first: a store product's grant travels the same door, and its owner id
 * is not a lesson's.
 */
class MakeUpOnFileDownload implements ShouldQueueAfterCommit
{
    public function __construct(private readonly MakeUpAttendance $makeUp) {}

    public function handle(AssetDownloaded $event): void
    {
        $asset = MediaAsset::withoutWorkspaceScope()->find($event->mediaAssetId);

        if ($asset === null || $asset->owner_type !== Lesson::class) {
            return;
        }

        $lesson = Lesson::withoutWorkspaceScope()->find($asset->owner_id);

        if ($lesson === null) {
            return;
        }

        $sessionId = $lesson->class_session_id
            ?? $lesson->release_session_id
            ?? ($lesson->type === LessonType::LiveSession->value ? $lesson->reference_id : null);

        $session = $sessionId === null ? null : ClassSession::withoutWorkspaceScope()->find((int) $sessionId);
        $student = User::query()->find($event->userId);

        if ($session === null || $student === null) {
            return;
        }

        $this->makeUp->handle($session, $student, AttendanceSource::File, $event->occurredAt);
    }
}
