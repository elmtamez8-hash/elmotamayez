<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages;

use App\Modules\Schools\Filament\Resources\GeneralLinkResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGeneralLinks extends ListRecords
{
    protected static string $resource = GeneralLinkResource::class;

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('لينك عامّ جديد'),
        ];
    }
}
