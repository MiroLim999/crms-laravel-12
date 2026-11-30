<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /** Wrong sign-ins for one username from one address before a pause. */
    private const MAX_ATTEMPTS = 5;

    /**
     * Wrong sign-ins from one address, whatever username is typed, before it is
     * paused for an hour. Each one is written to the audit log, which can never
     * be trimmed, so a script trying a new username every time must not be able to
     * add rows without end. Far above what a person mistyping ever reaches.
     */
    private const MAX_ATTEMPTS_PER_IP = 30;

    private const IP_DECAY_SECONDS = 3600;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Check the username and password, rate limited per username + IP, and per IP
     * alone. Nobody is signed in yet: the authenticator code comes next
     * (LoginController), so this only answers whose password it was.
     *
     * @throws ValidationException
     */
    public function authenticate(): User
    {
        $this->ensureIsNotRateLimited();

        $user = Auth::getProvider()->retrieveByCredentials(['username' => User::normalizeUsername($this->input('username'))]);
        $known = $user instanceof User;
        $valid = $known && Auth::getProvider()->validateCredentials($user, $this->only('password'));
        if (! $known) {
            // As slow as checking a real password, so the time taken does not
            // tell whether the username exists.
            Hash::make((string) $this->input('password'));
        }

        if (! $valid) {
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->ipThrottleKey(), self::IP_DECAY_SECONDS);

            // The typed password is never logged, only the username it was tried with.
            $username = Str::limit((string) $this->string('username'), 255, '');
            $audit = app(AuditLogger::class);
            $audit->log('auth.login_failed', description: $known
                ? "Wrong password ({$username})."
                : "Wrong username ({$username}).");

            if (RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
                $audit->log('auth.locked_out', description: "Too many failed sign-ins for {$username}; sign-in paused.");
            }
            // Logged once, on the attempt that reaches the limit; the paused
            // attempts after it are refused before they reach the log.
            if (RateLimiter::attempts($this->ipThrottleKey()) === self::MAX_ATTEMPTS_PER_IP) {
                $audit->log('auth.locked_out', description: 'Too many failed sign-ins from '.$this->ip().' with different usernames; sign-in from there paused for an hour.');
            }

            // The same answer whichever one was wrong, so the page cannot be used
            // to find out the username (the audit log says which it was).
            // The username stays in the form; the password is cleared.
            throw ValidationException::withMessages([
                'password' => 'Wrong username or password. Check them and try again.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }

    /**
     * @throws ValidationException
     */
    private function ensureIsNotRateLimited(): void
    {
        foreach ([$this->throttleKey() => self::MAX_ATTEMPTS, $this->ipThrottleKey() => self::MAX_ATTEMPTS_PER_IP] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                throw ValidationException::withMessages([
                    'username' => "Too many sign-in attempts. Try again in {$seconds} seconds.",
                ]);
            }
        }
    }

    private function ipThrottleKey(): string
    {
        return 'login-ip|'.$this->ip();
    }

    private function throttleKey(): string
    {
        return Str::transliterate(User::normalizeUsername($this->input('username')).'|'.$this->ip());
    }
}
