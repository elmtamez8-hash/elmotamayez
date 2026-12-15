<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolResource\Pages;

use App\Modules\Schools\Filament\Resources\SchoolResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSchools extends ListRecords
{
    protected static string $resource = SchoolResource::class;

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('مدرسة جديدة'),
        ];
    }
}
