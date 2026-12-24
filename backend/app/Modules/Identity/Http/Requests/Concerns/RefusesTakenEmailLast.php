<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Validator;

/**
 * «هذا البريد مسجّل بالفعل» — said only to a request that is complete otherwise,
 * and only so many times an hour to one address.
 *
 * ⛔ AS A `unique` RULE IT ANSWERED A REQUEST THAT COULD NEVER SUCCEED: post an
 * email with the terms left out and `errors.email` said whether it has an account,
 * writing nothing. Asked last, a probe of a free address has to create the account.
 *
 * ponytail: a complete form still tells a taken address from a free one — the
 * sentence is what sends a returning person to sign in. Hiding that too means
 * proving the mailbox BEFORE the account exists, which is a different signup.
 */
trait RefusesTakenEmailLast
{
    /** Taken-address answers one IP may collect in an hour — a school shares one. */
    private const TAKEN_ANSWERS_PER_HOUR = 20;

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [$this->refuseTakenEmail(...)];
    }

    private function refuseTakenEmail(Validator $validator, ?int $exceptUserId = null): void
    {
        if ($validator->errors()->isNotEmpty() || ! is_string($this->input('email'))) {
            return;
        }

        $key = 'taken-email:'.$this->ip();

        // Before the lookup, so past the cap a taken and a free address answer alike.
        abort_if(
            RateLimiter::tooManyAttempts($key, self::TAKEN_ANSWERS_PER_HOUR),
            429,
            'محاولات كثيرة. انتظر قليلاً ثم حاول من جديد.',
        );

        $taken = User::query()
            ->where('email', $this->input('email'))
            ->when($exceptUserId !== null, fn ($query) => $query->whereKeyNot($exceptUserId))
            ->exists();

        if ($taken) {
            RateLimiter::hit($key, 3600);
            $validator->errors()->add('email', 'هذا البريد الإلكتروني مسجّل بالفعل.');
        }
    }
}
