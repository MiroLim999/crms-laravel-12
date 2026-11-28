<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_renders(): void
    {
        User::factory()->create();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Sign In', false);
    }

    /**
     * There is no public self-registration. Nothing should answer on these paths.
     */
    public function test_no_registration_routes_exist(): void
    {
        $this->assertFalse(\Route::has('register'));

        foreach (['register', 'signup', 'sign-up'] as $path) {
            $this->get("/{$path}")->assertNotFound();
        }
    }

    public function test_users_can_sign_in(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        // Step 1: the right password is not enough on its own.
        $this->post(route('login.store'), [
            'username' => $user->username,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();

        // Step 2: the authenticator code.
        $this->post(route('two-factor.challenge.store'), [
            'code' => app(TwoFactor::class)->currentCode($user->two_factor_secret),
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_the_username_is_not_case_sensitive(): void
    {
        User::factory()->superAdmin()->create(['username' => 'registrar', 'password' => 'password']);

        $this->post(route('login.store'), ['username' => '  Registrar ', 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
    }

    public function test_authenticated_layout_has_responsive_navigation_controls(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('layout-menu-fixed-offcanvas', escape: false)
            ->assertSee('class="btn btn-sm btn-icon btn-outline-secondary rounded-pill layout-menu-toggle global-sidebar-toggle', escape: false)
            ->assertSee('data-menu-toggle-control', escape: false)
            ->assertSee('aria-controls="layout-menu"', escape: false)
            ->assertDontSee('sidebar-menu-toggle', escape: false);
    }

    public function test_sign_in_is_audit_logged(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        $this->signInWithCode($user);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->getKey(),
            'action' => 'auth.login',
        ]);
    }

    public function test_users_cannot_sign_in_with_a_bad_password(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        $this->from(route('login'))->post(route('login.store'), [
            'username' => $user->username,
            'password' => 'wrong-password',
        ])->assertRedirect(route('login'))
            ->assertSessionHasErrors(['password' => 'Wrong password. Check it and try again.'])
            ->assertSessionDoesntHaveErrors('username');

        $this->assertGuest();

        // Back on the form: the username is still there, the password is not.
        $this->get(route('login'))
            ->assertSee('value="'.$user->username.'"', false)
            ->assertSee('Wrong password.')
            ->assertDontSee('wrong-password');
    }

    public function test_an_unknown_username_is_named_as_the_wrong_one(): void
    {
        User::factory()->superAdmin()->create(['username' => 'clerk', 'password' => 'password']);

        $this->from(route('login'))->post(route('login.store'), [
            'username' => 'clark',
            'password' => 'password',
        ])->assertSessionHasErrors(['username' => 'No account uses this username. Check it and try again.'])
            ->assertSessionDoesntHaveErrors('password');

        $this->get(route('login'))->assertSee('value="clark"', false);
        $this->assertGuest();
    }

    public function test_users_can_sign_out(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_sign_in_is_rate_limited(): void
    {
        $user = User::factory()->superAdmin()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.store'), [
                'username' => $user->username,
                'password' => 'wrong-password',
            ]);
        }

        $this->post(route('login.store'), [
            'username' => $user->username,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('username');

        $this->assertStringContainsString(
            'Too many sign-in attempts',
            session('errors')->first('username'),
        );
    }

    public function test_a_new_username_each_time_cannot_fill_the_audit_log(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        // A script trying a different username every time, from one address.
        for ($i = 0; $i < 40; $i++) {
            $this->post(route('login.store'), [
                'username' => "guess{$i}",
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('username');
        }

        // 30 failures are logged, then one note that the address is paused; the rest never reach the log.
        $this->assertSame(30, AuditLog::where('action', 'auth.login_failed')->count());
        $this->assertSame(1, AuditLog::where('action', 'auth.locked_out')->count());
        $this->assertStringContainsString('Too many sign-in attempts', session('errors')->first('username'));

        // The right password from that address waits too, until the pause ends.
        $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password'])
            ->assertSessionHasErrors('username');
        $this->assertGuest();
    }

    // ------------------------------------------------- forced password change

    public function test_a_temporary_password_locks_the_user_to_the_change_screen(): void
    {
        $user = User::factory()->superAdmin()->withTemporaryPassword()->create();

        foreach (['dashboard', 'records.index', 'documents.create', 'settings.edit'] as $route) {
            $this->actingAs($user)
                ->get(route($route))
                ->assertRedirect(route('password.change'));
        }

        $this->actingAs($user)->get(route('password.change'))->assertOk();
    }

    public function test_changing_the_temporary_password_releases_the_lock(): void
    {
        $user = User::factory()->superAdmin()->withTemporaryPassword()->create([
            'password' => 'temp-password',
        ]);

        $this->actingAs($user)->post(route('password.change.store'), [
            'current_password' => 'temp-password',
            'password' => 'NewPassw0rd',
            'password_confirmation' => 'NewPassw0rd',
        ])->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertNotNull($user->password_changed_at);
        $this->assertTrue(Hash::check('NewPassw0rd', $user->password));

        $this->actingAs($user)->get(route('records.index'))->assertOk();
    }

    public function test_the_temporary_password_cannot_be_reused(): void
    {
        $user = User::factory()->superAdmin()->withTemporaryPassword()->create([
            'password' => 'TempPass123',
        ]);

        $this->actingAs($user)->post(route('password.change.store'), [
            'current_password' => 'TempPass123',
            'password' => 'TempPass123',
            'password_confirmation' => 'TempPass123',
        ])->assertSessionHasErrors('password');

        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_logout_is_reachable_while_a_password_change_is_pending(): void
    {
        $user = User::factory()->superAdmin()->withTemporaryPassword()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect(route('login'));
    }

    // ------------------------------------------------------- account settings

    public function test_any_role_can_change_their_own_password(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'AnotherPass1',
            'password_confirmation' => 'AnotherPass1',
        ])->assertSessionHas('success');

        $this->assertTrue(Hash::check('AnotherPass1', $user->fresh()->password));
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        $this->actingAs($user)->put(route('settings.password.update'), [
            'current_password' => 'not-my-password',
            'password' => 'AnotherPass1',
            'password_confirmation' => 'AnotherPass1',
        ])->assertSessionHasErrors('current_password');
    }

    public function test_audit_entries_never_store_raw_passwords(): void
    {
        $user = User::factory()->superAdmin()->create(['password' => 'password']);

        $this->signInWithCode($user);

        $this->assertGreaterThan(0, AuditLog::count());
        foreach (AuditLog::all() as $entry) {
            $blob = json_encode([$entry->old_values, $entry->new_values]);
            $this->assertStringNotContainsString('password"', (string) $blob);
        }
    }

    /** Both steps of signing in: the password, then the authenticator code. */
    private function signInWithCode(User $user, string $password = 'password'): void
    {
        $this->post(route('login.store'), ['username' => $user->username, 'password' => $password])
            ->assertRedirect(route('two-factor.challenge'));
        $this->post(route('two-factor.challenge.store'), [
            'code' => app(TwoFactor::class)->currentCode($user->two_factor_secret),
        ])->assertRedirect(route('dashboard'));
    }
}
