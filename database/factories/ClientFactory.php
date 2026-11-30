<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * Phase 4: the stock factory was an empty stub (no fields), so no
 * test could create a client. Defaults mirror a verified client;
 * use ->unverified() for the not-yet-verified state.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Client>
 */
class ClientFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            // Low fixes (L9): plain value - the model's 'hashed'
            // cast hashes it once (same pattern as UserFactory).
            // The old Hash::make() here still worked, but the
            // cast is the single hashing point now.
            'password' => 'password',
            'otp' => null,
            'is_verified' => true,
            'otp_expires_at' => null,
            'otp_attempts' => 0,
        ];
    }

    /**
     * A client that has registered but not verified the OTP yet.
     *
     * Medium fixes (M1): the OTP is stored HASHED now - the
     * factory stores Hash::make('123456'), so tests verify with
     * the plaintext '123456' (the code the user would receive by
     * email) and can never read the code back out of the DB.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_verified' => false,
            'otp' => Hash::make('123456'),
            'otp_expires_at' => now()->addMinutes(10),
            'otp_attempts' => 0,
        ]);
    }
}
