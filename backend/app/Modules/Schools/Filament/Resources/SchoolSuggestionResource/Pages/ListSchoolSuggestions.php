<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\SchoolSuggestionResource\Pages;

use App\Modules\Schools\Filament\Resources\SchoolSuggestionResource;
use Filament\Resources\Pages\ListRecords;

class ListSchoolSuggestions extends ListRecords
{
    protected static string $resource = SchoolSuggestionResource::class;

    /** No «create»: a suggestion is written by a student, never by the panel. */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
