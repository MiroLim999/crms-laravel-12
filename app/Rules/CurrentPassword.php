<?php

namespace App\Rules;

use App\Models\User;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The signed-in account's current password, with limited tries: someone at an
 * open session must not be able to guess it and then replace the authenticator,
 * the recovery codes or the password.
 *
 * The tries are counted per account, for every form that asks for it together.
 */
class CurrentPassword implements ValidationRule
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var User $user */
        $user = Auth::user();
        $key = 'current-password|'.$user->getKey();

        // Counted before the password is checked, so that many requests sent at
        // the same moment cannot get past the limit. A right one clears it.
        if (RateLimiter::hit($key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            $fail("Too many wrong passwords. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.');

            return;
        }

        if (is_string($value) && Hash::check($value, $user->password)) {
            RateLimiter::clear($key);

            return;
        }

        app(AuditLogger::class)->log(
            'auth.password_check_failed',
            $user,
            description: 'A wrong current password was entered while signed in.',
        );
        $fail('That is not your current password.');
    }
}
