<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Client;
use App\Models\Watchlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (I4): rule-based recommendations, phase 1 - NO AI.
 *
 * - Similar: same category, price within +-20% of the reference
 *   auction's price in force, status 'active', the reference
 *   itself excluded, ending soonest first.
 * - Recommended: the client's top 2 interest categories (from
 *   watchlists + bids), active auctions there they have NOT bid
 *   on, ending soonest first; a client with no history falls back
 *   to active auctions ending soonest.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class RecommendationTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function activeAuction(Category $category, float $startingPrice, array $overrides = []): Auction
    {
        return Auction::factory()->create(array_merge([
            'category_id' => $category->id,
            'starting_price' => $startingPrice,
            'current_price' => null,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
            'status' => 'active',
        ], $overrides));
    }

    public function test_similar_returns_same_category_within_20_percent(): void
    {
        $category = Category::factory()->create();
        $otherCategory = Category::factory()->create();

        $reference = $this->activeAuction($category, 1000);

        $inRange = $this->activeAuction($category, 1100, ['end_time' => now()->addHours(2)]);
        $tooCheap = $this->activeAuction($category, 500);
        $tooExpensive = $this->activeAuction($category, 1500);
        $this->activeAuction($otherCategory, 1000);
        $this->activeAuction($category, 1000, ['status' => 'ended']);

        $this->getJson("/api/site/auctions/{$reference->id}/similar")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $inRange->id);
    }

    public function test_similar_uses_current_price_when_bids_exist(): void
    {
        $category = Category::factory()->create();
        $client = $this->verifiedClient();

        // Reference price in force is 1200 (a bid moved it from
        // 1000): the +-20% band is 960-1440.
        $reference = $this->activeAuction($category, 1000, ['current_price' => 1200]);

        $inRange = $this->activeAuction($category, 1400);
        $this->activeAuction($category, 900);

        $this->getJson("/api/site/auctions/{$reference->id}/similar")
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $inRange->id);
    }

    public function test_recommended_uses_watchlist_and_bid_categories_and_excludes_bid_on(): void
    {
        $phones = Category::factory()->create(['name' => 'Phones']);
        $laptops = Category::factory()->create(['name' => 'Laptops']);
        $cars = Category::factory()->create(['name' => 'Cars']);

        $client = $this->verifiedClient();

        $watched = $this->activeAuction($phones, 100);
        $bidOn = $this->activeAuction($laptops, 200);

        Watchlist::create(['client_id' => $client->id, 'auction_id' => $watched->id]);

        Bid::create([
            'auction_id' => $bidOn->id,
            'client_id' => $client->id,
            'bid_value' => 210,
            'name' => $client->name,
            'email' => $client->email,
            'product_title' => $bidOn->title,
        ]);

        $phoneCandidate = $this->activeAuction($phones, 150, ['end_time' => now()->addHours(3)]);
        $laptopCandidate = $this->activeAuction($laptops, 250, ['end_time' => now()->addHours(2)]);
        $carCandidate = $this->activeAuction($cars, 5000);

        Sanctum::actingAs($client, ['*'], 'site');

        $response = $this->getJson('/api/site/recommended')->assertStatus(200);

        $ids = collect($response->json('data'))->pluck('id')->all();

        // Both interest categories are recommended, ending soonest
        // first (the laptop candidate ends before the phone one,
        // and the watched auction - which the client never bid on -
        // ends last, in a day).
        $this->assertSame(
            [$laptopCandidate->id, $phoneCandidate->id, $watched->id],
            $ids
        );

        // The auction the client already bid on is never recommended.
        $this->assertNotContains($bidOn->id, $ids);

        // A category with no interest is not recommended.
        $this->assertNotContains($carCandidate->id, $ids);
    }

    public function test_recommended_falls_back_to_ending_soonest_without_history(): void
    {
        $category = Category::factory()->create();

        $soon = $this->activeAuction($category, 100, ['end_time' => now()->addHour()]);
        $later = $this->activeAuction($category, 200, ['end_time' => now()->addDay()]);
        $this->activeAuction($category, 300, ['status' => 'ended']);

        Sanctum::actingAs($this->verifiedClient(), ['*'], 'site');

        $this->getJson('/api/site/recommended')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $soon->id)
            ->assertJsonPath('data.1.id', $later->id);
    }

    public function test_recommended_requires_authentication(): void
    {
        $this->getJson('/api/site/recommended')->assertStatus(401);
    }
}
