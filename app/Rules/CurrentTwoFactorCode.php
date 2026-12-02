<?php

namespace App\Rules;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TwoFactor;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The code the signed-in account's authenticator app shows now: with the
 * password, it is what lets someone set up another phone or make new recovery
 * codes. The password alone, seen over a shoulder, is not enough.
 *
 * With `allowRecoveryCode`, one of the account's recovery codes works instead
 * (and is crossed off): for a phone that is lost.
 *
 * Each app code works once, as at sign-in. Tries are limited per account and
 * counted before the code is checked, like CurrentPassword. Ask for the
 * password first, in its own validate() call, so a wrong password never uses
 * up a recovery code.
 */
class CurrentTwoFactorCode implements ValidationRule
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    /** Whether the code given was a recovery code (crossed off now). */
    public bool $usedRecoveryCode = false;

    public function __construct(private readonly bool $allowRecoveryCode = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        /** @var User $user */
        $user = Auth::user();

        // Nothing set up yet to ask for (EnsureTwoFactorIsEnabled sends such an account to set it up).
        if (! $user->hasTwoFactor()) {
            return;
        }

        $key = 'current-code|'.$user->getKey();
        if (RateLimiter::hit($key, self::DECAY_SECONDS) > self::MAX_ATTEMPTS) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            $fail("Too many wrong codes. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.');

            return;
        }

        $code = is_string($value) ? $value : '';
        $step = app(TwoFactor::class)->verify((string) $user->two_factor_secret, $code, $user->two_factor_last_step);
        if ($step !== null && $user->useTwoFactorStep($step)) {
            RateLimiter::clear($key);

            return;
        }

        if ($this->allowRecoveryCode && $user->useRecoveryCode($code)) {
            RateLimiter::clear($key);
            $this->usedRecoveryCode = true;

            return;
        }

        app(AuditLogger::class)->log(
            'auth.two_factor_check_failed',
            $user,
            description: 'A wrong authenticator code was entered in Account Settings.',
        );

        $fail($this->allowRecoveryCode
            ? 'That code is not right, or was already used. Enter the code your authenticator app shows now, or one of your recovery codes if the phone is lost.'
            : 'That code is not right, or was already used. Enter the code your authenticator app shows now (wait for a new one if you just used it).');
    }
}
