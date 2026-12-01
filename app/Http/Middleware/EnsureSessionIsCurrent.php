<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionStamp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out a browser whose sign-in no longer counts: the password was changed
 * or recovered, or the authenticator was set up again, since it signed in
 * (SessionStamp). Also one that never signed in fully: a session from before
 * stamps, or one opened by a "remember me" cookie, which skipped the code.
 *
 * Runs app-wide before the other account checks. A no-op for guests.
 */
class EnsureSessionIsCurrent
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        $matches = SessionStamp::matches($request, $user);
        if ($matches === true) {
            return $next($request);
        }

        $this->audit->log(
            'auth.session_ended',
            $user,
            description: $matches === false
                ? 'A browser still signed in from before the password or the authenticator was changed was signed out.'
                : 'A browser signed in without the password and the code (an older sign-in, or a remembered browser) was signed out.',
            actor: $user,
        );

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $message = $matches === false
            ? 'You were signed out because your password or authenticator app was changed. Sign in again.'
            : 'Sign in again to continue.';

        if ($request->expectsJson()) {
            abort(401, $message);
        }

        return redirect()->route('login')->with('warning', $message);
    }
}
