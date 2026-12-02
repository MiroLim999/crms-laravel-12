<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SessionStamp;
use App\Support\FirstRunSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Set up CRMS: the one-time page where the Super Admin chooses their own name,
 * username and password. There is no default account with a known password.
 *
 * Open only while no account exists, and by default only on the CRMS computer
 * itself (FirstRunSetup::allowedFrom).
 */
class SetupController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function create(Request $request): RedirectResponse|View
    {
        if (! FirstRunSetup::needed()) {
            return redirect()->route('login');
        }

        return view('auth.setup', [
            'allowed' => FirstRunSetup::allowedFrom($request),
            'needsToken' => FirstRunSetup::needsToken(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! FirstRunSetup::needed()) {
            return redirect()->route('login')->with('info', 'CRMS is already set up. Sign in.');
        }

        abort_unless(FirstRunSetup::allowedFrom($request), 403, 'Set up CRMS on the CRMS computer itself.');

        // Where the address cannot show the request came from the CRMS computer
        // (Docker), the token from `php artisan crms:setup-token` shows it instead.
        if (FirstRunSetup::needsToken()) {
            $request->validate([
                'setup_token' => ['required', 'string', 'max:64', function (string $attribute, string $value, \Closure $fail): void {
                    if (! FirstRunSetup::tokenMatches($value)) {
                        $fail('That is not the setup token. Run php artisan crms:setup-token on the CRMS computer to see it.');
                    }
                }],
            ], [
                'setup_token.required' => 'Enter the setup token. Run php artisan crms:setup-token on the CRMS computer to see it.',
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => User::usernameRules(),
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ], User::USERNAME_MESSAGES);

        // Two setup forms sent at once: the second waits for the first to finish,
        // then finds the account and makes none.
        $user = Cache::lock('crms-setup', 30)->block(15, fn (): ?User => DB::transaction(function () use ($validated): ?User {
            if (User::query()->exists()) {
                return null;
            }

            return User::create([
                'name' => trim($validated['name']),
                'username' => User::normalizeUsername($validated['username']),
                'password' => $validated['password'],
                'must_change_password' => false,
            ]);
        }));

        if ($user === null) {
            return redirect()->route('login')->with('info', 'CRMS is already set up. Sign in.');
        }

        FirstRunSetup::forgetToken();

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        SessionStamp::start($request, $user);
        $user->forceFill(['password_changed_at' => now(), 'last_login_at' => now()])->save();

        $this->audit->log('user.created', $user, description: 'Account made at Set up CRMS.');

        return redirect()
            ->route('settings.edit')
            ->with('success', 'CRMS is set up. Next, make your recovery codes below: they are the way back in if you forget your password.');
    }
}
