<?php

declare(strict_types=1);

namespace App\Modules\Identity\Listeners;

use App\Modules\Identity\Actions\TerminateAuthSession;
use App\Modules\Identity\Http\Controllers\PanelHandoffController;
use App\Modules\Identity\Models\AuthSession;
use App\Modules\Identity\Support\SessionEndReason;
use Illuminate\Auth\Events\Logout;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signing out of `/admin` ends the device row that signing in wrote.
 *
 * ⛔ Until now it did not: `RecordPanelSignIn` hangs off `Login` and nothing hung
 * off `Logout`, so an operator who pressed «تسجيل الخروج» kept a row reading
 * `active` on their devices screen and in the device count.
 *
 * ⚠️ THE FRAMEWORK'S EVENT, for the reason `RecordPanelSignIn` gives: Filament owns
 * the logout controller, and the API's cookie branch (`AuthController::logout()`)
 * logs the same guard out from a second place.
 *
 * ⚠️ NOT QUEUED. `SessionGuard::logout()` fires this BEFORE the caller invalidates
 * the session, so the id read here is still the one the row was written under;
 * a queued listener would have no session at all.
 */
class EndPanelSessionOnLogout
{
    public const LEFT = 'panel_signed_out_user';

    public function __construct(private readonly TerminateAuthSession $terminate) {}

    public function handle(Logout $event): void
    {
        if ($event->guard !== 'web') {
            return;
        }

        $request = request();

        if ($event->user !== null) {
            // Read by `PanelLogoutResponse`, which runs after the guard has
            // forgotten who this was.
            $request->attributes->set(self::LEFT, $event->user->getAuthIdentifier());
        }

        if (! $request->hasSession()) {
            return;
        }

        $session = AuthSession::query()
            ->active()
            ->whereNull('token_id')
            ->where('session_id', $request->session()->getId())
            ->first();

        if ($session !== null) {
            $this->terminate->handle($session, SessionEndReason::Logout);
        }

        $this->endOriginToken($event, $request->session()->get(PanelHandoffController::ORIGIN_TOKEN));
    }

    /**
     * A panel entered from the site (`PanelHandoffController`) remembers the
     * site token that asked for it; leaving the panel ends that sign-in too,
     * or the site tab beside it stays signed in after «تسجيل الخروج».
     *
     * ponytail: a panel signed into at `/admin/login` directly carries no such
     * token, so the site in that browser is left alone — the server cannot know
     * what sits in its localStorage.
     */
    private function endOriginToken(Logout $event, mixed $tokenId): void
    {
        if (! is_int($tokenId) || $event->user === null) {
            return;
        }

        $session = AuthSession::query()
            ->where('user_id', $event->user->getAuthIdentifier())
            ->where('token_id', $tokenId)
            ->first();

        if ($session !== null) {
            $this->terminate->handle($session, SessionEndReason::Logout);

            return;
        }

        // A token minted before sessions existed has no row.
        PersonalAccessToken::query()
            ->whereKey($tokenId)
            ->where('tokenable_id', $event->user->getAuthIdentifier())
            ->delete();
    }
}
