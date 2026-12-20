<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Somebody pressed the button of a document they are allowed to keep, and the
 * bytes were there to send (spec 042 · research R6).
 *
 * Pressed, not merely requested: the viewer's own frame asks for the same file
 * as the page opens, and opening a page is not taking the file.
 */
class AssetDownloaded
{
    use Dispatchable;

    public function __construct(
        public readonly int $mediaAssetId,
        public readonly int $userId,
        public readonly CarbonInterface $occurredAt,
    ) {}
}
