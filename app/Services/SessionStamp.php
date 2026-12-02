<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Which password and authenticator a signed-in session was opened with, when
 * it was opened, and when it was last used.
 *
 * A full sign-in (password and code) stamps its session. Changing the
 * password, recovering it, or setting up the authenticator again changes what
 * the stamp is made from, so every other browser still signed in with the old
 * ones no longer matches and is signed out at its next click
 * (EnsureSessionIsCurrent). The browser that made the change is stamped again
 * and stays in.
 *
 * Works with any session driver: nothing has to find the other sessions.
 */
final class SessionStamp
{
    public const KEY = 'auth.stamp';

    /** When the full sign-in happened (Unix time). */
    public const SIGNED_IN_AT = 'auth.signed_in_at';

    /** When the account was last used in this session: a request that was not a background check. */
    public const ACTIVE_AT = 'auth.active_at';

    /** Sent by a page's background checks, which do not count as using CRMS. */
    public const BACKGROUND_HEADER = 'X-CRMS-Background';

    /**
     * The stamp for the account as it is now: a keyed hash of its id, its
     * password hash and its stored (encrypted) authenticator key, so the
     * session never holds either one.
     */
    public static function for(User $user): string
    {
        $attributes = $user->getAttributes();

        return hash_hmac('sha256', implode('|', [
            (string) $user->getKey(),
            (string) ($attributes['password'] ?? ''),
            (string) ($attributes['two_factor_secret'] ?? ''),
            (string) $user->two_factor_confirmed_at?->getTimestamp(),
        ]), (string) config('app.key'));
    }

    /** A full sign-in just happened: stamp it, and start its clocks now. */
    public static function start(Request $request, User $user): void
    {
        $request->session()->put([
            self::KEY => self::for($user),
            self::SIGNED_IN_AT => now()->getTimestamp(),
            self::ACTIVE_AT => now()->getTimestamp(),
        ]);
    }

    /**
     * Stamp this session for the account as it is now (after this browser
     * changed the password or the authenticator). The sign-in keeps its age.
     */
    public static function keep(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, self::for($user));
        if (! is_int($request->session()->get(self::SIGNED_IN_AT))) {
            $request->session()->put(self::SIGNED_IN_AT, now()->getTimestamp());
        }
    }

    /** null: the session was never stamped (opened before stamps, or by a "remember me" cookie). */
    public static function matches(Request $request, User $user): ?bool
    {
        $stamp = $request->session()->get(self::KEY);
        if (! is_string($stamp)) {
            return null;
        }

        return hash_equals(self::for($user), $stamp);
    }

    /** Whether the request is only a page's background check, not someone using CRMS. */
    public static function isBackground(Request $request): bool
    {
        return $request->headers->get(self::BACKGROUND_HEADER) === '1';
    }
}
