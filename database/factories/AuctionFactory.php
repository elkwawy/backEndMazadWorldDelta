<?php

namespace Database\Factories;

use App\Models\Category;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Phase 4: an active auction inside its time window by default, so
 * tests can bid on it immediately. Override `status`, `start_time`,
 * `end_time` or `current_price` per test as needed.
 *
 * Note: `images` is stored as a JSON array of stored paths (medium
 * fixes, M13); the model's accessor turns it into public URLs on read.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Auction>
 */
class AuctionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'description' => fake()->paragraph(),
            'paymentLink' => 'https://example.com/pay',
            'images' => ['auctions/test.jpg'],
            'starting_price' => 100.00,
            'current_price' => null,
            'category_id' => Category::factory(),
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
            'status' => 'active',
            'winner_id' => null,
            // Wave 1 (H2): anti-sniping on, 5-minute extensions, none used yet.
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
            // Wave 2-A (E6): no reserve price by default.
            'reserve_price' => null,
            // Wave Final (H5/A5): admin-created auction, unscheduled.
            'seller_id' => null,
            'published_at' => null,
        ];
    }
}
