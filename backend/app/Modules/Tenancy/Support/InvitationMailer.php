<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Mail\TeamInvitationMail;
use App\Modules\Tenancy\Models\Invitation;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Mails a fresh invitation to the address it names: the team page and the panel.
 *
 * ⚠️ IT NEVER THROWS. The invitation exists either way and its link is on the
 * sender's screen, so `false` means «send it yourself», never «not invited».
 *
 * ⚠️ AND IT IS CAPPED. The address is typed by any academy owner, and one mail
 * account carries every verification and password mail on the platform: without a
 * ceiling one owner could spend it, or fill a stranger's inbox.
 */
final class InvitationMailer
{
    public const PER_ADDRESS_PER_DAY = 3;

    public const PER_WORKSPACE_PER_DAY = 50;

    public static function link(Invitation $invitation): string
    {
        return config('cms.site_url').'/invitations/'.$invitation->plainToken;
    }

    public static function send(Workspace $workspace, Invitation $invitation): bool
    {
        $address = 'invitation-mail:address:'.sha1(mb_strtolower(trim($invitation->email)));
        $sender = 'invitation-mail:workspace:'.$workspace->getKey();

        if (RateLimiter::tooManyAttempts($address, self::PER_ADDRESS_PER_DAY)
            || RateLimiter::tooManyAttempts($sender, self::PER_WORKSPACE_PER_DAY)) {
            return false;
        }

        RateLimiter::hit($address, 86_400);
        RateLimiter::hit($sender, 86_400);

        try {
            Mail::to($invitation->email)->send(new TeamInvitationMail(
                $workspace->name,
                Roles::label($invitation->role),
                self::link($invitation),
            ));

            return true;
        } catch (Throwable $failed) {
            // The class alone: an SMTP refusal quotes the address it refused.
            Log::error('tenancy.invitation_mail.failed', ['exception' => $failed::class]);

            return false;
        }
    }
}
