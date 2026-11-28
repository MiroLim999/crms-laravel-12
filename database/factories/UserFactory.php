<?php

namespace Database\Factories;

use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * A made-up CRMS account (there are no roles: one account does everything).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'username' => fn () => strtolower(fake()->unique()->bothify('user.????##')),
            'password' => static::$password ??= Hash::make('password'),
            'must_change_password' => false,
            'password_changed_at' => now(),
            'remember_token' => Str::random(10),
            // Two-factor sign-in is required, so a made-up account has it set up.
            'two_factor_secret' => fn () => app(TwoFactor::class)->newSecret(),
            'two_factor_confirmed_at' => now(),
        ];
    }

    /** No authenticator set up yet: sent to set one up before anything else. */
    public function withoutTwoFactor(): static
    {
        return $this->state(fn () => [
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }

    /**
     * Holds a temporary password and must change it before doing anything else.
     */
    public function withTemporaryPassword(): static
    {
        return $this->state(fn () => [
            'must_change_password' => true,
            'password_changed_at' => null,
        ]);
    }
}
