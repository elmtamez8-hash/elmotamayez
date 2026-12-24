<?php

declare(strict_types=1);

namespace App\Modules\Store\Http\Resources;

use App\Modules\Media\Models\MediaAsset;
use App\Modules\Store\Models\StoreItem;
use App\Modules\Store\Support\StoreSettings;
use Illuminate\Http\Request;

/**
 * The teacher's view of a product: the buyer's fields plus what only the shelf
 * needs — the commission rate, the prices in major units for the form to fill
 * from (it never converts), and the uploaded file's state.
 *
 * ⚠️ `commission_bps` LIVES HERE AND NOT ON THE BUYER'S RESOURCE. It used to be
 * sent with the buyer's catalogue too: the platform's cut of a price is the
 * teacher's business, not the student's.
 *
 * @mixin StoreItem
 */
class ManageStoreItemResource extends StoreItemResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'commission_bps' => StoreSettings::commissionBps(),
            'price' => $this->price,
            'shipping_fee' => $this->shipping_fee,
            // For the form's subject picker to fill from.
            'subject_slug' => $this->whenLoaded('subject', fn (): ?string => $this->subject?->slug),
            'file' => $this->whenLoaded('mediaAsset', fn (): ?array => $this->mediaAsset instanceof MediaAsset ? [
                'uuid' => $this->mediaAsset->uuid,
                'name' => $this->mediaAsset->original_filename,
                'status' => $this->mediaAsset->status->value,
            ] : null),
            // The file before this one, while it can still be brought back: saving the
            // product with this uuid as `media_asset_uuid` restores it.
            'previous_file' => $this->whenLoaded('keptFiles', function (): ?array {
                $previous = $this->keptFiles->firstWhere('id', '!==', $this->media_asset_id);

                return $previous === null ? null : [
                    'uuid' => $previous->uuid,
                    'name' => $previous->original_filename,
                    'kept_until' => $previous->updated_at?->copy()->addDays(StoreItem::REPLACED_FILE_DAYS)->toIso8601String(),
                ];
            }),
        ];
    }
}
