<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Wave Final (H5): a seller account.
 *
 * Defaults mirror a freshly registered seller: status 'pending',
 * never verified. Use ->approved() for a seller that may create
 * auctions, or create(['status' => 'approved']) directly.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Seller>
 */
class SellerFactory extends Factory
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
            'password' => 'password',
            'phone' => fake()->phoneNumber(),
            'business_name' => fake()->company(),
            'status' => 'pending',
            'verified_at' => null,
        ];
    }

    /**
     * An admin-approved seller (may create auctions).
     */
    public function approved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'approved',
            'verified_at' => now(),
        ]);
    }
}
