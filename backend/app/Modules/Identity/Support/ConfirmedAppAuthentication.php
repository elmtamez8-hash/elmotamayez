<?php

declare(strict_types=1);

namespace App\Modules\Identity\Support;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The panel's authenticator, counting an enrolment only once it is CONFIRMED.
 *
 * Filament reads a stored secret as «enabled», and the product stores the secret
 * when the QR code is shown. Somebody who opened that screen and left it was
 * then asked, at `/admin`, for a code no app of theirs could produce.
 */
class ConfirmedAppAuthentication extends AppAuthentication
{
    public function isEnabled(Authenticatable $user): bool
    {
        return parent::isEnabled($user) && $user instanceof User && $user->hasTwoFactorEnabled();
    }
}
