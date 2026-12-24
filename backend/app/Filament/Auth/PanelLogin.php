<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Modules\Identity\Listeners\RecordPanelSignIn;
use App\Modules\Identity\Models\AuthSession;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;

/**
 * `/admin/login`, minus the two things that outlived an ended device.
 *
 * ⛔ NO «تذكّرني». The recaller cookie signs the browser back in with no password
 * and no second factor, so ending the session on «أجهزتي» ended nothing.
 *
 * ⛔ AND THE ROW FOLLOWS THE SESSION ID. The stock page regenerates it once more
 * AFTER the `Login` event the row was written from, so every eviction destroyed
 * an id no browser was carrying.
 */
class PanelLogin extends Login
{
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
        ]);
    }

    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $row = session()->get(RecordPanelSignIn::ROW_KEY);

        if ($response !== null && $row !== null) {
            AuthSession::query()->whereKey($row)->update(['session_id' => session()->getId()]);
        }

        return $response;
    }
}
