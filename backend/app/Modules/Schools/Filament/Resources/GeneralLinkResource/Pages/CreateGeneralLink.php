<?php

declare(strict_types=1);

namespace App\Modules\Schools\Filament\Resources\GeneralLinkResource\Pages;

use App\Models\User;
use App\Modules\Schools\Actions\SaveSchoolLink;
use App\Modules\Schools\Filament\Resources\GeneralLinkResource;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class CreateGeneralLink extends CreateRecord
{
    protected static string $resource = GeneralLinkResource::class;

    /**
     * ⚠️ NOT `new SchoolLink($data)`: the Action asks the permission again,
     * refuses a url that is not `https://`, and writes the link as GENERAL
     * (`school_id` null, no stage, year or track) whatever the form sent.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        try {
            return app(SaveSchoolLink::class)->handle($actor, $data, null, null);
        } catch (DomainException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $this->halt();

            throw $e; // unreachable: `halt()` throws
        }
    }
}
