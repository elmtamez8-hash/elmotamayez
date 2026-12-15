<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolResource\Pages;

use App\Modules\Marketplace\Support\MarketplaceCache;
use App\Modules\Schools\Filament\Resources\SchoolResource;
use App\Shared\Traits\EditsTranslatableRecord;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditSchool extends EditRecord
{
    // `name` is a translatable JSON column: without this the field reads
    // `[object Object]`, and saving untouched renames the school to it.
    use EditsTranslatableRecord;

    protected static string $resource = SchoolResource::class;

    /**
     * No DeleteAction — a school is hidden, never deleted ({@see SchoolResource}).
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [];
    }

    /** `stages()->sync()` fires nothing on the school (A8). */
    protected function afterSave(): void
    {
        MarketplaceCache::flush();
    }
}
