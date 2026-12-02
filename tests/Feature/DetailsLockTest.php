<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The account's name and username can be changed once from Account Settings;
 * `php artisan crms:unlock-details` allows one more change.
 */
class DetailsLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_first_change_saves_and_locks_both(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa']);

        $this->actingAs($user)
            ->from(route('settings.edit'))
            ->put(route('settings.profile.update'), ['current_password' => 'password', 'name' => 'Rosa Reyes', 'username' => 'rosa'])
            ->assertSessionHas('success');

        $user->refresh();
        $this->assertSame('Rosa Reyes', $user->name);
        $this->assertNotNull($user->details_locked_at);
    }

    public function test_settings_shows_name_and_username_without_a_way_to_edit_them(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa']);

        $this->actingAs($user)
            ->get(route('settings.edit'))
            ->assertSee('Rosa')
            ->assertSee('rosa')
            ->assertDontSee('Save details')
            ->assertDontSee(route('settings.profile.update'));
    }

    public function test_a_locked_account_cannot_change_them_again(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa']);
        $user->forceFill(['details_locked_at' => now()])->save();

        $this->actingAs($user)
            ->from(route('settings.edit'))
            ->put(route('settings.profile.update'), ['current_password' => 'password', 'name' => 'Someone Else', 'username' => 'else'])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('error');

        $user->refresh();
        $this->assertSame('Rosa', $user->name);
        $this->assertSame('rosa', $user->username);
    }

    public function test_saving_without_a_change_does_not_lock(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa']);

        $this->actingAs($user)
            ->put(route('settings.profile.update'), ['current_password' => 'password', 'name' => 'Rosa', 'username' => 'rosa'])
            ->assertSessionHas('info');

        $this->assertNull($user->refresh()->details_locked_at);
    }

    public function test_the_unlock_command_allows_one_more_change(): void
    {
        $user = User::factory()->create(['name' => 'Rosa', 'username' => 'rosa']);
        $user->forceFill(['details_locked_at' => now()])->save();

        $this->artisan('crms:unlock-details')->assertSuccessful();

        $this->assertNull($user->refresh()->details_locked_at);
        $this->assertTrue(AuditLog::where('action', 'user.details_unlocked')->exists());
    }
}
