<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\CurrentPassword;
use App\Services\AuditLogger;
use App\Services\SessionStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Forced password change: at the first sign-in, and after
 * `php artisan crms:reset-password`.
 *
 * Reachable while EnsurePasswordIsChanged is blocking everything else, which is
 * why it is a separate flow from the voluntary change in account settings.
 */
class PasswordChangeController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function edit(Request $request): RedirectResponse|View
    {
        // Nothing to force - send them on their way.
        if (! $request->user()->must_change_password) {
            return redirect()->route('dashboard');
        }

        return view('auth.change-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', new CurrentPassword],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);

        $user = $request->user();

        // Reusing the current password would defeat the point of forcing a change.
        if (Hash::check($validated['password'], $user->password)) {
            return back()->withErrors([
                'password' => 'Choose a password different from your current one.',
            ]);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();
        // Signed in here with the temporary password: this browser stays in,
        // any other still signed in with it is signed out.
        $request->session()->regenerate();
        SessionStamp::keep($request, $user);

        $this->audit->log(
            'user.password_changed',
            $user,
            description: 'Password chosen at sign-in.',
        );

        return redirect()
            ->route('dashboard')
            ->with('success', 'Your password has been updated.');
    }
}
