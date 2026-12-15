<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages;

use App\Models\User;
use App\Modules\Schools\Actions\SaveSchoolLink;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource;
use App\Modules\Schools\Models\SchoolLink;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class EditGeneralLink extends EditRecord
{
    protected static string $resource = GeneralLinkResource::class;

    /** @return array<int, Action> */
    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * ⚠️ NOT `$record->update($data)` — the same Action as every other door.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User && $record instanceof SchoolLink, 403);

        try {
            return app(SaveSchoolLink::class)->handle($actor, $data, $record);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $this->halt();

            throw $e; // unreachable: `halt()` throws
        }
    }
}
