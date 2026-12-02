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
 * Signs out a browser whose sign-in no longer counts:
 *
 *  - the password was changed or recovered, or the authenticator was set up
 *    again, since it signed in (SessionStamp);
 *  - it never signed in fully: a session from before stamps, or one opened by
 *    a "remember me" cookie, which skipped the code;
 *  - it was not used for crms.session.idle_minutes. A page's background check
 *    (X-CRMS-Background: 1) does not count as using it, so a PC left on a page
 *    that polls is signed out too;
 *  - it signed in more than crms.session.max_hours ago.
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

        $session = $request->session();
        $now = now()->getTimestamp();
        $idleMinutes = (int) config('crms.session.idle_minutes', 30);
        $maxHours = (int) config('crms.session.max_hours', 12);

        $reason = match (SessionStamp::matches($request, $user)) {
            false => 'changed',
            null => 'unstamped',
            true => null,
        };

        if ($reason === null) {
            // A session stamped before these clocks existed starts them now.
            $signedInAt = $session->get(SessionStamp::SIGNED_IN_AT);
            $activeAt = $session->get(SessionStamp::ACTIVE_AT);
            if (! is_int($signedInAt)) {
                $session->put(SessionStamp::SIGNED_IN_AT, $signedInAt = $now);
            }
            if (! is_int($activeAt)) {
                $activeAt = $now;
            }

            $reason = match (true) {
                $now - $signedInAt > $maxHours * 3600 => 'too_long',
                $now - $activeAt > $idleMinutes * 60 => 'idle',
                default => null,
            };
        }

        if ($reason === null) {
            if (! SessionStamp::isBackground($request)) {
                $session->put(SessionStamp::ACTIVE_AT, $now);
            }

            return $next($request);
        }

        return $this->signOut($request, $user, $reason, $idleMinutes, $maxHours);
    }

    private function signOut(Request $request, User $user, string $reason, int $idleMinutes, int $maxHours): Response
    {
        [$description, $message] = match ($reason) {
            'changed' => [
                'A browser still signed in from before the password or the authenticator was changed was signed out.',
                'You were signed out because your password or authenticator app was changed. Sign in again.',
            ],
            'idle' => [
                "Signed out after {$idleMinutes} minutes without use.",
                "You were signed out after {$idleMinutes} minutes without use. Sign in again.",
            ],
            'too_long' => [
                "Signed out {$maxHours} hours after signing in.",
                "You were signed out {$maxHours} hours after signing in. Sign in again.",
            ],
            default => [
                'A browser signed in without the password and the code (an older sign-in, or a remembered browser) was signed out.',
                'Sign in again to continue.',
            ],
        };

        $this->audit->log('auth.session_ended', $user, description: $description, actor: $user);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = $request->expectsJson()
            ? response()->json(['message' => $message, 'signed_out' => $reason], 401)
            : redirect()->route('login')->with('warning', $message);

        // Pages kept by the browser go too, so Back shows nothing of them.
        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
