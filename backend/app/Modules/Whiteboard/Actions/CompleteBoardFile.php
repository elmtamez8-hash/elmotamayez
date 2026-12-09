<?php

declare(strict_types=1);

namespace App\Modules\Whiteboard\Actions;

use App\Modules\Media\Actions\CompleteMediaUpload;
use App\Modules\Media\Enums\MediaAssetStatus;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Support\MediaProviderResolver;
use App\Modules\Whiteboard\Models\Board;
use App\Modules\Whiteboard\Support\WhiteboardSettings;
use App\Shared\Actions\Action;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Settle a board file's upload: PNG, JPEG or PDF, nothing else — decided by
 * `CompleteMediaUpload` from the bytes, not the name. Only THIS board's asset
 * answers; any other reads as missing.
 */
final class CompleteBoardFile extends Action
{
    /** What may be placed on a page as a picture. */
    public const MIMES = ['image/png', 'image/jpeg'];

    /** What a board's file may be: a picture, or a whole PDF for file mode (a PDF is never a picture). */
    public const DOCUMENT_MIMES = ['image/png', 'image/jpeg', 'application/pdf'];

    /**
     * The largest PDF kept whole (file mode) — the screen's `PDF_FILE_MODE_MAX_BYTES`.
     * Past it every open downloads and holds the whole file on each student's device,
     * so the server refuses it too: the screen's check is a number the client chose.
     */
    public const PDF_MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(
        private readonly CompleteMediaUpload $complete,
        private readonly MediaProviderResolver $providers,
    ) {}

    public function handle(Board $board, string $assetUuid): MediaAsset
    {
        $asset = self::find($board, $assetUuid);

        if (! $asset instanceof MediaAsset) {
            throw new ModelNotFoundException('لم نجد الملف. أعد رفعه.');
        }

        $asset = $this->complete->handle($asset, self::DOCUMENT_MIMES);

        // Measured on the bytes that arrived (`size_bytes` is the disk's length once ready).
        if ($asset->status === MediaAssetStatus::Ready && $asset->mime_type === 'application/pdf'
            && (int) $asset->size_bytes > self::PDF_MAX_BYTES) {
            $this->refuse($asset, 'حجم ملف PDF يتجاوز 20 ميجابايت.');
        }

        // The board's allowance, on the bytes that arrived — the declared size was the client's.
        if ($asset->status === MediaAssetStatus::Ready
            && RequestBoardFile::heldBytes($board, (int) $asset->getKey()) + (int) $asset->size_bytes > WhiteboardSettings::maxBoardFileBytes()) {
            $this->refuse($asset, 'امتلأت السعة المسموح بها لملفات هذه السبّورة.');
        }

        return $asset;
    }

    private function refuse(MediaAsset $asset, string $reason): void
    {
        $this->providers->for($asset)->delete($asset);
        $asset->forceFill(['status' => MediaAssetStatus::Failed, 'failure_reason' => $reason, 'ready_at' => null])->save();
    }

    public static function find(Board $board, string $assetUuid): ?MediaAsset
    {
        return MediaAsset::query()
            ->withoutWorkspaceScope()
            ->where('uuid', $assetUuid)
            ->where('owner_type', Board::class)
            ->where('owner_id', $board->getKey())
            ->first();
    }
}
