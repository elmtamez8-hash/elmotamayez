<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolResource\Pages;

use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Schools\Filament\Resources\SchoolResource;
use Filament\Resources\Pages\CreateRecord;

/**
 * The default `handleRecordCreation()` (`new School($data)`) is right here: the
 * model is platform-owned, so there is no workspace to stamp, and every column
 * the form sends is fillable. The slug is not sent (`dehydrated(false)`): an
 * admin-made school has none.
 */
class CreateSchool extends CreateRecord
{
    protected static string $resource = SchoolResource::class;

    /** `stages()->sync()` fires nothing on the school (A8): flush once all of it is written. */
    protected function afterCreate(): void
    {
        MarketplaceCache::flush();
    }
}
