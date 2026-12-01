<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Which password and authenticator a signed-in session was opened with.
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

    /** Stamp this session for the account as it is now. */
    public static function keep(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, self::for($user));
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
}
