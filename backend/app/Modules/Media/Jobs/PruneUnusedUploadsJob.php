<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Community\Models\Conversation;
use App\Modules\Media\Actions\DeleteMediaAsset;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Store\Models\StoreItem;
use App\Shared\Traits\RunsAlone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Files uploaded and then never used: a chat picture no message carries, and a
 * product file no product names (buyers are always served the product's current
 * file). A chat picture goes after a day, so a draft being written is never touched.
 * A product file stays thirty days from the moment it was replaced
 * (`SaveStoreItem` stamps `updated_at`), so a wrong replacement can be undone.
 */
class PruneUnusedUploadsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsAlone;

    /** Files from before this rule existed are left where they are. */
    private const SINCE = '2026-12-25 00:00:00';

    public function handle(DeleteMediaAsset $delete): void
    {
        foreach ([[Conversation::class, 'messages', 1], [StoreItem::class, 'store_items', StoreItem::REPLACED_FILE_DAYS]] as [$owner, $table, $days]) {
            MediaAsset::query()->withoutWorkspaceScope()
                ->where('owner_type', $owner)
                ->where('created_at', '>=', self::SINCE)
                ->where('updated_at', '<', now()->subDays($days))
                ->whereNotExists(fn ($used) => $used->from($table)->whereColumn("{$table}.media_asset_id", 'media_assets.id'))
                ->lazyById()
                ->each(fn (MediaAsset $asset) => $delete->handle($asset));
        }
    }
}
