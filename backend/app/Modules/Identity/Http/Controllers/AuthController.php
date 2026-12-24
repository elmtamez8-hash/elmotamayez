<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Actions\AttachReferral;
use App\Modules\Identity\Actions\RegisterAccount;
use App\Modules\Identity\Actions\RegisterStudent;
use App\Modules\Identity\Actions\StartAuthSession;
use App\Modules\Identity\Actions\TerminateAuthSession;
use App\Modules\Identity\Actions\TerminateOtherSessions;
use App\Modules\Identity\Actions\UpdateAccountDetails;
use App\Modules\Identity\Data\RegisterAccountData;
use App\Modules\Identity\Data\RegisterStudentData;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Http\Requests\ForgotPasswordRequest;
use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Requests\RegisterRequest;
use App\Modules\Identity\Http\Requests\RegisterStudentRequest;
use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\AuthSession;
use App\Modules\Identity\Support\PlatformRole;
use App\Modules\Identity\Support\SessionEndReason;
use App\Modules\Identity\Support\TwoFactorChallenges;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function register(
        RegisterRequest $request,
        RegisterAccount $action,
        AttachReferral $referrals,
    ): JsonResponse {
        $user = $action->handle(RegisterAccountData::fromArray($request->validated()));

        // ⚠️ AFTER the account exists and never blocking it: an unknown or
        // duplicate code attaches nothing and is not an error. Composed here
        // rather than threaded through the DTO because BOTH register doors need
        // it, and one Action reached from two controllers is one rule — a
        // parameter added to two DTOs and two Actions is two.
        $referrals->handle($user, $request->validated('referral_code'));

        return response()->json(UserResource::make($user), 201);
    }

    public function registerStudent(
        RegisterStudentRequest $request,
        RegisterStudent $action,
        StartAuthSession $startSession,
        AttachReferral $referrals,
    ): JsonResponse {
        $user = $action->handle(RegisterStudentData::fromArray($request->validated()));

        $referrals->handle($user, $request->validated('referral_code'));

        // Signed in straight away: the student came from a teacher's booking CTA
        // and sending them back to a login form would drop that intent.
        $result = $startSession->handle($user, $request);

        return response()->json([
            'user' => UserResource::make($user),
            'token' => $result->plainTextToken,
            'session_uuid' => $result->session->uuid,
        ], 201);
    }

    public function login(LoginRequest $request, StartAuthSession $startSession): JsonResponse
    {
        $user = User::where('email', $request->validated('email'))->first();

        // An unknown address costs one hash too: without it the refusal came back
        // faster and said by its timing what the sentence hides.
        if ($user === null) {
            Hash::make((string) $request->validated('password'));
        }

        if ($user === null || ! Hash::check($request->validated('password'), $user->password)) {
            throw ValidationException::withMessages([
                'email' => __('The provided credentials are incorrect.'),
            ]);
        }

        // A correct password on a two-factor account issues NO token (SC-007).
        // Issuing one and then restricting it would mean any flaw in the
        // restriction is a full sign-in with the password alone.
        if ($user->hasTwoFactorEnabled()) {
            return response()->json([
                'two_factor' => true,
                'challenge' => TwoFactorChallenges::issue($user),
            ]);
        }

        $result = $startSession->handle($user, $request);

        return response()->json([
            'user' => UserResource::make($user),
            'token' => $result->plainTextToken,
            // Kept by the client so it can ask why it was signed out after the
            // token is already gone.
            'session_uuid' => $result->session->uuid,
        ]);
    }

    /**
     * ⛔ **`currentAccessToken()` IS NOT ALWAYS A TOKEN, AND ASSUMING IT WAS
     * CRASHED THE ONE REQUEST THAT MUST NEVER FAIL.**
     *
     * Measured on production 2026-09-16: `Call to undefined method
     * Laravel\Sanctum\TransientToken::getKey()`, 500, `userId: 1`. Sanctum's
     * `statefulApi()` authenticates a same-domain request by the SESSION COOKIE
     * when one is present — and every teacher on this platform has one, because
     * `/admin` is session-based — and for that request `currentAccessToken()`
     * returns a {@see TransientToken}: a marker meaning «there is no token
     * here», with no key, no id and nothing to delete.
     *
     * ⚠️ AND THE 500 WAS THE SMALL HALF. The line threw BEFORE anything was
     * revoked, so «تسجيل الخروج» left the session alive while the browser
     * cleared its own storage and moved to `/login` — the account stayed signed
     * in on a machine whose owner had just asked to leave it. That is the same
     * failure `StartAuthSession`'s device limit exists to prevent, reached from
     * the opposite direction.
     *
     * The two shapes are answered separately because they ARE separate: a
     * bearer token is a row to revoke, a cookie session is state to invalidate,
     * and neither instrument can end the other. The `instanceof` is the same
     * predicate {@see User::currentTokenId()} uses — this branch keeps the
     * OBJECT because it has to delete it, and that is the only reason it is
     * spelled here rather than read from there.
     */
    public function logout(Request $request, TerminateAuthSession $terminate): JsonResponse
    {
        $token = $this->currentUser($request)->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $session = AuthSession::query()->where('token_id', $token->getKey())->first();

            if ($session !== null) {
                $terminate->handle($session, SessionEndReason::Logout);
            } else {
                // A token minted before this feature existed has no session row.
                $token->delete();
            }

            /*
            | Leaving the site leaves `/admin` too. In production the two share an
            | origin, so this request carries the panel's cookie and `statefulApi()`
            | has started its session; it is ended only when it is the SAME person's.
            | (Locally the panel sits on another host, its cookie never rides here,
            | and this is a no-op.)
            */
            if ($request->hasSession() && Auth::guard('web')->id() === $token->tokenable_id) {
                $this->endWebSession($request);
            }

            return response()->json(null, 204);
        }

        /*
        | The cookie half. `logout()` alone clears the guard and leaves the
        | session id valid, so a stolen cookie still names a live session —
        | `invalidate()` is what actually ends it, and the token regenerate
        | keeps the next form on the login page from being refused.
        |
        | Guarded on the session's existence rather than assumed: this route is
        | in the `api` group, and a request that arrived with a bearer token has
        | no session at all — which is the branch above, but a future caller
        | reaching here without one must not trade a 500 for a 500.
        */
        $this->endWebSession($request);

        return response()->json(null, 204);
    }

    private function endWebSession(Request $request): void
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(UserResource::make($this->currentUser($request)));
    }

    /**
     * Through {@see UpdateAccountDetails}, the Action the panel already uses: it
     * owns «a new address drops its verification» and «the owner is told», so the
     * two doors that change an address cannot disagree about either. The password
     * a new address costs is checked by the request and never reaches the write.
     */
    public function updateProfile(UpdateProfileRequest $request, UpdateAccountDetails $action): JsonResponse
    {
        $user = $action->handle($this->currentUser($request), $request->profile());

        return response()->json(UserResource::make($user->fresh()));
    }

    public function changePassword(
        ChangePasswordRequest $request,
        TerminateOtherSessions $terminateOthers,
    ): JsonResponse {
        $request->ensureCurrentPasswordIsValid();

        $user = $this->currentUser($request);
        $user->update(['password' => $request->validated('password')]);
        // A reset link mailed before this change could still replace the new password.
        Password::broker()->deleteToken($user);

        // Every other session goes (FR-031). If the password was changed because
        // it leaked, leaving the intruder signed in defeats the change.
        $terminateOthers->handle(
            $user,
            SessionEndReason::PasswordChange,
            'تم تغيير كلمة مرور حسابك.',
            $this->currentTokenId($request),
        );

        return response()->json(['message' => 'Password changed successfully.']);
    }

    public function sendVerificationEmail(Request $request): JsonResponse
    {
        if ($this->currentUser($request)->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email already verified.']);
        }

        $this->currentUser($request)->sendEmailVerificationNotification();

        return response()->json(['message' => 'Verification link sent.']);
    }

    /**
     * Reached from a mail client, so it answers with a redirect to the site, never
     * JSON: the person clicking it is looking at a browser tab, not an API client.
     * The account comes from the SIGNED `{id}`, because there is no token here.
     */
    public function verifyEmail(Request $request): RedirectResponse
    {
        // The route's only guard — see `routes/api.php`. An expired or tampered
        // signature is answered like a wrong hash: the sign-in page with
        // `verified=0`, never a bare 403, and before the id is even read.
        if (! $request->hasValidSignature()) {
            return redirect()->away(config('cms.site_url').'/login?verified=0');
        }

        $user = User::query()->find((int) $request->route('id'));

        /*
        | ⛔ A CLICK IS NOT ENOUGH (security scan 2026-12-22, F76). It proves who
        | reads the mailbox, not who holds the account — and a confirmed parent address is
        | what hands somebody a child. A stranger who signed up with the real parent's
        | email was confirmed by that parent's own click. So a parent finishes signed in,
        | on `/verify-email` → `confirmEmail()`. So does everybody else but a student:
        | a staff invitation is accepted on a confirmed address (2026-12-24). A student's
        | account never becomes staff, and a minor awaiting consent cannot sign in at all.
        */
        if ($user !== null && $user->platform_role !== PlatformRole::Student && ! $user->hasVerifiedEmail()) {
            return redirect()->away(config('cms.site_url').'/verify-email?'.http_build_query([
                'id' => $request->route('id'),
                'hash' => $request->route('hash'),
                'expires' => $request->query('expires'),
                'signature' => $request->query('signature'),
            ]));
        }

        return redirect()->away(config('cms.site_url').'/login?verified='.($this->markConfirmed($request) ? '1' : '0'));
    }

    /** The same signed link, finished by the account it was mailed for (F76). */
    public function confirmEmail(Request $request): JsonResponse
    {
        abort_unless($request->hasValidSignature(), 422);
        abort_unless($this->currentUser($request)->getKey() === (int) $request->route('id'), 403);
        abort_unless($this->markConfirmed($request), 422);

        return response()->json(['message' => 'Email verified.']);
    }

    /** False when the link does not name the account's CURRENT address. The caller has checked the signature. */
    private function markConfirmed(Request $request): bool
    {
        // Locked, so the address the hash is checked against is the one being marked:
        // `UpdateAccountDetails` may be moving it at this very moment.
        [$valid, $confirmed] = DB::transaction(function () use ($request): array {
            $user = User::query()->whereKey((int) $request->route('id'))->lockForUpdate()->first();
            $valid = $user !== null
                && hash_equals((string) $request->route('hash'), sha1((string) $user->getEmailForVerification()));

            return [$valid, $valid && ! $user->hasVerifiedEmail() && $user->markEmailAsVerified() ? $user : null];
        });

        if ($confirmed !== null) {
            // `markEmailAsVerified()` fires nothing on its own, and a guardian
            // named by email is found by this event.
            event(new Verified($confirmed));
        }

        return $valid;
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        // After the response has left: the mail is sent in this request, so a
        // known address used to answer slower than an unknown one.
        defer(fn () => Password::sendResetLink(['email' => $email]));

        /*
        | ⛔ ONE ANSWER WHATEVER HAPPENED. `__($status)` said «لا يوجد حساب بهذا
        | البريد» for an unknown address and «انتظر قليلاً» only for a known one
        | (the broker throttles per existing account) — an unauthenticated oracle
        | for who has an account here. The broker still decides what is sent.
        */
        return response()->json(['message' => __('passwords.sent')]);
    }

    /**
     * ⚠️ AND IT SIGNS THE OTHER DEVICES OUT, EXACTLY AS {@see changePassword()}
     * DOES. Two doors change a password and only one of them revoked anything —
     * and the door that did not is the one somebody uses AFTER a compromise. An
     * intruder who phished a reset link and signed in keeps a Sanctum token in
     * `localStorage`; the victim resets, and that token is untouched for ever.
     *
     * ⚠️ `remember_token` IS NOT THAT REVOCATION. It governs Laravel's remember-me
     * cookie and has no bearing on a bearer token or on an `auth_sessions` row.
     * Neither is `PasswordReset`: the event reaches no listener in this tree.
     *
     * ⚠️ `$keepTokenId` IS NULL HERE, and that is the difference from the sibling.
     * Somebody changing their password is signed in on the screen they did it
     * from; somebody resetting one holds no token yet, so there is nothing to
     * keep and every live session belongs to whoever had the old password.
     */
    public function resetPassword(
        ResetPasswordRequest $request,
        TerminateOtherSessions $terminateOthers,
    ): JsonResponse {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use ($terminateOthers): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $terminateOthers->handle(
                    $user,
                    SessionEndReason::PasswordChange,
                    'تمت إعادة تعيين كلمة مرور حسابك.',
                );

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            // «No such account» and «bad token» are one answer, as in `forgotPassword()`.
            throw ValidationException::withMessages(['email' => [__('passwords.token')]]);
        }

        return response()->json(['message' => __($status)]);
    }
}
