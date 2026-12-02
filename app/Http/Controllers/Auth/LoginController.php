<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\AuditLogger;
use App\Services\SignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Sign-in and sign-out.
 *
 * There is no registration counterpart by design: the one account is made
 * once on the Set up CRMS page (SetupController).
 */
class LoginController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly SignIn $signIn) {}

    public function create(Request $request): View
    {
        // The browser signed itself out after a while unused (idle-signout.js),
        // unless the server already said why.
        if ($request->query('signed_out') === 'idle' && ! $request->session()->has('warning')) {
            $minutes = (int) config('crms.session.idle_minutes', 30);
            $request->session()->now('warning', "You were signed out after {$minutes} minutes without use. Sign in again.");
        }

        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $user = $request->authenticate();

        // The password was right; with an authenticator set up, its code comes next.
        if ($user->hasTwoFactor()) {
            SignIn::await($request, $user);

            return redirect()->route('two-factor.challenge');
        }

        // Not set up yet (an account from before two-factor sign-in, or one whose
        // authenticator was reset): signed in, and EnsureTwoFactorIsEnabled sends
        // it to set one up before anything else.
        return $this->signIn->complete($request, $user);
    }

    public function destroy(Request $request): RedirectResponse|Response
    {
        $idle = $request->input('reason') === 'idle';
        $this->audit->log('auth.logout', $request->user(), description: $idle
            ? 'Signed out by the browser after '.(int) config('crms.session.idle_minutes', 30).' minutes without use.'
            : 'Signed out.');

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = $request->expectsJson() ? response()->noContent() : redirect()->route('login');
        // The pages the browser kept go too, so Back after signing out shows
        // nothing of them (browsers act on it on localhost and over HTTPS).
        $response->headers->set('Clear-Site-Data', '"cache"');

        return $response;
    }
}
