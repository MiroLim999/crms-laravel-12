<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The last part of signing in, shared by both ways it can end: the password
 * page (an account whose authenticator is not set up yet) and the
 * authenticator code page.
 *
 * There is no "remember me": a remembered browser would skip both the
 * password and the code, so every sign-in asks for them.
 */
class SignIn
{
    /** Session key of a password that was right, waiting for the authenticator code. */
    public const PENDING = 'login.two_factor';

    /** How long the code page waits after the password before starting over. */
    public const PENDING_MINUTES = 5;

    public function __construct(private readonly AuditLogger $audit) {}

    public function complete(Request $request, User $user, string $description = 'Signed in.'): RedirectResponse
    {
        $request->session()->forget(self::PENDING);

        Auth::login($user);
        $request->session()->regenerate();
        // A new form token too: none from before signing in works after it.
        $request->session()->regenerateToken();
        // This browser signed in with the password and code as they are now
        // (EnsureSessionIsCurrent signs it out once either changes elsewhere,
        // or after a while unused, or after crms.session.max_hours).
        SessionStamp::start($request, $user);

        $user->forceFill(['last_login_at' => now()])->save();

        $this->audit->log('auth.login', $user, description: $description);

        if ($user->must_change_password) {
            return redirect()
                ->route('password.change')
                ->with('warning', 'Choose your own password before you start.');
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Remember a right password while the code is asked for. Nobody is signed
     * in yet: until the code is right, the session only holds who it is for.
     */
    public static function await(Request $request, User $user): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'user' => $user->getKey(),
            'until' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
        ]);
    }

    /** The account whose right password is waiting for its code, or null. */
    public static function pending(Request $request): ?User
    {
        $state = $request->session()->get(self::PENDING);
        if (! is_array($state) || ($state['until'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        $user = User::find($state['user'] ?? null);
        if ($user === null || ! $user->hasTwoFactor()) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $user;
    }
}
