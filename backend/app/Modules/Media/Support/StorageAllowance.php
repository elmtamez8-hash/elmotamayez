<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Community\Models\Conversation;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Tenancy\Support\PlatformSettings;
use DomainException;

/**
 * How much of OUR disk one workspace may hold — lesson files, store files and
 * whiteboard files together. Video lives at the provider and chat has its own
 * daily limit, so neither counts here.
 *
 * A workspace with no approved teacher gets a tenth: enough to prepare a first
 * course while the application is read.
 */
final class StorageAllowance
{
    private const UNAPPROVED_SHARE = 10;

    public static function heldBytes(int $workspaceId): int
    {
        return (int) MediaAsset::query()->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('provider', 'local')
            ->where('kind', '!=', MediaKind::Video)
            ->where('owner_type', '!=', Conversation::class)
            ->where('status', '!=', MediaAssetStatus::Failed)
            // A ticket nobody used holds no bytes; it stops counting once it is long expired.
            ->where(fn ($query) => $query
                ->where('status', '!=', MediaAssetStatus::Pending)
                ->orWhere('created_at', '>', now()->subDay()))
            ->selectRaw('SUM(COALESCE(size_bytes, ?)) as held', [MediaLimits::maxSizeBytes(MediaKind::Document)])
            ->toBase()
            ->value('held');
    }

    /** @param int|null $bytes what is about to be stored; null when the client did not say */
    public static function hasRoomFor(int $workspaceId, ?int $bytes): bool
    {
        $bytes ??= MediaLimits::maxSizeBytes(MediaKind::Document);

        return self::heldBytes($workspaceId) + $bytes
            <= self::shareOf($workspaceId, (int) PlatformSettings::get('media.max_workspace_bytes'));
    }

    public static function assertRoomFor(int $workspaceId, ?int $bytes): void
    {
        if (! self::hasRoomFor($workspaceId, $bytes)) {
            throw new DomainException(
                'امتلأت السعة المخصّصة لملفاتك. احذف ملفات لم تعد تحتاجها، أو تواصل مع إدارة المنصة لزيادتها.',
            );
        }
    }

    /** The whole of a ceiling for a workspace with an approved teacher, a tenth of it before that. */
    public static function shareOf(int $workspaceId, int $ceiling): int
    {
        $approved = TeacherProfile::query()->withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('approval_status', TeacherProfile::STATUS_APPROVED)
            ->exists();

        return $approved ? $ceiling : intdiv($ceiling, self::UNAPPROVED_SHARE);
    }
}
