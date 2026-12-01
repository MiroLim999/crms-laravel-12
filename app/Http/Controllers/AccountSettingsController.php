<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\CurrentPassword;
use App\Rules\CurrentTwoFactorCode;
use App\Services\AuditLogger;
use App\Services\SessionStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Account settings: the account's own name, username and password, its
 * authenticator app and its recovery codes.
 *
 * Every change asks for the current password. Setting up another phone and
 * making new recovery codes also ask for the authenticator app's code, so a
 * password seen over a shoulder is not enough to take over the account.
 */
class AccountSettingsController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function edit(Request $request): View
    {
        return view('settings.edit', ['user' => $request->user()]);
    }

    /**
     * Name and username can be changed once: the first save that changes them
     * locks both (`php artisan crms:unlock-details` opens them again).
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->details_locked_at !== null) {
            return back()->with('error', 'Your name and username were already changed once and can no longer be edited here.');
        }

        // The username is what signing in and "Forgot password?" ask for:
        // changed by someone else, it would lock the owner out.
        $request->validate([
            'current_password' => ['required', new CurrentPassword],
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => [...User::usernameRules(), Rule::unique('users', 'username')->ignore($user->getKey())],
        ], User::USERNAME_MESSAGES + ['username.unique' => 'Another account already uses this username.']);

        $validated['name'] = trim($validated['name']);
        $validated['username'] = User::normalizeUsername($validated['username']);

        $user->fill($validated);

        if (! $user->isDirty()) {
            return back()->with('info', 'Nothing to save: your details were already like that.');
        }

        $this->audit->saveAndLog('user.updated', $user, 'Name or username changed from account settings.');
        // That was the one change allowed: both are locked from now on.
        $user->forceFill(['details_locked_at' => now()])->save();

        return back()->with('success', 'Your details have been saved. Your name and username are now locked.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', new CurrentPassword],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $request->user()->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();
        $this->keepThisSignIn($request);

        $this->audit->log(
            'user.password_changed',
            $request->user(),
            description: 'Password changed from account settings.',
        );

        return back()->with('success', 'Your password has been updated. Any other browser signed in to CRMS has been signed out.');
    }

    /**
     * Forget the authenticator app, for a new phone or a lost one. The account
     * is sent straight to set one up again: two-factor sign-in stays required.
     * Needs the password and the app's code, or a recovery code when the phone
     * is lost.
     */
    public function resetTwoFactor(Request $request): RedirectResponse
    {
        $request->validate([
            'two_factor_password' => ['required', new CurrentPassword],
        ]);

        $code = new CurrentTwoFactorCode(allowRecoveryCode: true);
        $request->validate([
            'two_factor_code' => ['required', 'string', 'max:32', $code],
        ], [
            'two_factor_code.required' => 'Enter the code from your authenticator app, or a recovery code if the phone is lost.',
        ]);

        $user = $request->user();
        $user->forgetTwoFactor();
        $this->keepThisSignIn($request);

        $left = $user->recoveryCodesLeft();
        $this->audit->log(
            'user.two_factor_reset',
            $user,
            description: 'Authenticator app reset from account settings; a new one must be set up.'
                .($code->usedRecoveryCode ? " Confirmed with a recovery code ({$left} code".($left === 1 ? '' : 's').' left).' : ''),
        );

        return redirect()
            ->route('two-factor.setup')
            ->with('info', 'Set up the authenticator app on your new phone. Any other browser signed in to CRMS has been signed out.');
    }

    /**
     * Ten new one-time recovery codes for "Forgot password?", replacing the old
     * ones. They are shown once, on the page this redirects to. Needs the
     * password and the authenticator app's code.
     */
    public function generateRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validate([
            'recovery_password' => ['required', new CurrentPassword],
        ]);

        $request->validate([
            'recovery_app_code' => ['required', 'string', 'max:32', new CurrentTwoFactorCode],
        ], [
            'recovery_app_code.required' => 'Enter the code from your authenticator app.',
        ]);

        $codes = $request->user()->generateRecoveryCodes();

        $this->audit->log(
            'user.recovery_codes_generated',
            $request->user(),
            description: 'New recovery codes made from account settings (the old ones no longer work).',
        );

        return back()
            ->with('recovery_codes', $codes)
            ->with('success', 'Your new recovery codes are ready. Write them down now: they are shown only once.');
    }

    /**
     * This browser made the change and stays signed in (with a new session id);
     * every other browser still signed in with the old password or
     * authenticator is signed out at its next click (EnsureSessionIsCurrent).
     */
    private function keepThisSignIn(Request $request): void
    {
        $request->session()->regenerate();
        SessionStamp::keep($request, $request->user());
    }
}
