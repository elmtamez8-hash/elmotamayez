<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Responses;

use App\Modules\Identity\Http\Controllers\PanelHandoffController;
use App\Modules\Identity\Listeners\EndPanelSessionOnLogout;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Illuminate\Http\RedirectResponse;

/**
 * Leaving `/admin` leaves the site as well.
 *
 * The panel is a cookie session and the site a token in `localStorage`, which
 * no server can reach — so the panel's «تسجيل الخروج» lands on the site's sign-in
 * page with a one-time `?signout=<code>` (`PanelHandoffController::mintSignOut`),
 * and `SignedInRedirect` ends the token there once the server accepts the code. A panel
 * entered through the bridge has its token ended server-side already
 * (`EndPanelSessionOnLogout`); this covers the one typed in at `/admin/login`.
 */
class PanelLogoutResponse implements LogoutResponse
{
    public function toResponse($request): RedirectResponse
    {
        $userId = $request->attributes->get(EndPanelSessionOnLogout::LEFT);
        $signOut = is_int($userId) || is_string($userId)
            ? '&signout='.PanelHandoffController::mintSignOut($userId)
            : '';

        return redirect()->away(config('cms.site_url').'/login?ended=logout'.$signOut);
    }
}
