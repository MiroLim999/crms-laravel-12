<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SignIn;
use App\Services\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Step 2 of signing in: the 6-digit code from the authenticator app, after a
 * right password (LoginController). A recovery code works instead when the
 * phone is not at hand; it is crossed off as for "Forgot password?". Not after
 * the password was set with a recovery code (User::needsAppCode): then only the
 * app's code is taken, until it has been used once, so recovery codes alone can
 * never replace both the password and the phone.
 *
 * Nobody is signed in until this step passes. A few wrong codes pause it.
 */
class TwoFactorChallengeController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    public const APP_ONLY_MESSAGE = 'Your password was just reset with a recovery code, so this sign-in needs the code from your authenticator app. '
        .'Lost the phone too? Run php artisan crms:reset-password on the CRMS computer.';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SignIn $signIn,
        private readonly TwoFactor $twoFactor,
    ) {}

    public function create(Request $request): View|RedirectResponse
    {
        $pending = SignIn::pending($request);
        if ($pending === null) {
            return $this->startOver();
        }

        return view('auth.two-factor-challenge', ['appOnly' => $pending['user']->needsAppCode()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $pending = SignIn::pending($request);
        if ($pending === null) {
            return $this->startOver();
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:32', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ], [
            'code.required_without' => 'Enter the 6-digit code from your authenticator app.',
        ]);

        /** @var User $user */
        $user = $pending['user'];
        $key = 'two-factor|'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'code' => "Too many wrong codes. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.',
            ]);
        }

        // A recovery code: for a phone that is lost, broken or not at hand.
        if (filled($validated['recovery_code'] ?? null)) {
            if ($user->needsAppCode()) {
                // Not a wrong guess, so nothing is counted, and the code is not used up.
                throw ValidationException::withMessages([
                    'recovery_code' => self::APP_ONLY_MESSAGE,
                ]);
            }

            if ($user->useRecoveryCode((string) $validated['recovery_code'])) {
                RateLimiter::clear($key);
                $left = $user->recoveryCodesLeft();

                return $this->signIn
                    ->complete($request, $user, $pending['remember'], "Signed in with a recovery code instead of the authenticator app ({$left} code".($left === 1 ? '' : 's').' left).')
                    ->with('warning', 'You signed in with a recovery code. If your phone is lost, set up the authenticator again in Account Settings, and make new recovery codes.');
            }

            return $this->refuse($user, $key, 'recovery_code', 'That recovery code is not right, or was already used.');
        }

        $step = $this->twoFactor->verify((string) $user->two_factor_secret, (string) $validated['code'], $user->two_factor_last_step);
        if ($step === null) {
            return $this->refuse($user, $key, 'code', 'That code is not right. Enter the code your app shows now (check that this computer\'s clock is right).');
        }

        RateLimiter::clear($key);
        // Each code works once: a code seen on the screen cannot be used again.
        // The app's code was right: recovery codes work at this step again.
        $user->forceFill(['two_factor_last_step' => $step, 'password_recovered_at' => null])->save();

        return $this->signIn->complete($request, $user, $pending['remember']);
    }

    private function refuse(User $user, string $key, string $field, string $message): never
    {
        RateLimiter::hit($key, self::DECAY_SECONDS);
        $this->audit->log(
            'auth.two_factor_failed',
            $user,
            description: $field === 'recovery_code'
                ? 'A wrong recovery code was entered at the authenticator step of signing in.'
                : 'A wrong authenticator code was entered after a right password.',
            actor: $user,
        );

        throw ValidationException::withMessages([$field => $message.' '.$this->triesLeftNote($key)]);
    }

    /** What happens next, so the pause never comes as a surprise. */
    private function triesLeftNote(string $key): string
    {
        $left = RateLimiter::remaining($key, self::MAX_ATTEMPTS);
        $minutes = intdiv(self::DECAY_SECONDS, 60);

        return $left <= 0
            ? "Sign-in is now paused for {$minutes} minutes."
            : "{$left} ".($left === 1 ? 'try' : 'tries')." left before sign-in pauses for {$minutes} minutes.";
    }

    private function startOver(): RedirectResponse
    {
        return redirect()
            ->route('login')
            ->with('warning', 'Sign in again: enter your username and password first.');
    }
}
