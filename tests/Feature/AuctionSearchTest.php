<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wave 1 (E5): auction search & filters on GET /v1/auctions/show.
 *
 * - q searches title and description (LIKE).
 * - min_price / max_price filter on current_price.
 * - status filters active / ended.
 * - ending_soon=1 returns active auctions ending within 24 hours.
 * - sort: latest (default), ending_soonest, price_asc, price_desc.
 * - The historical ?categoryId= filter still works.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class AuctionSearchTest extends TestCase
{
    use RefreshDatabase;

    private function auction(array $overrides = []): Auction
    {
        return Auction::factory()->create($overrides);
    }

    public function test_search_by_q_matches_title_and_description(): void
    {
        $this->auction(['title' => 'iPhone 15 Pro', 'description' => 'Like new phone']);
        $this->auction(['title' => 'Samsung Galaxy', 'description' => 'An iPhone competitor, sealed box']);
        $this->auction(['title' => 'Wooden Chair', 'description' => 'Solid oak chair']);

        $response = $this->getJson('/api/v1/auctions/show?q=iPhone');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 2);
        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertContains('iPhone 15 Pro', $titles);
        $this->assertContains('Samsung Galaxy', $titles);
    }

    public function test_price_range_filters_on_current_price(): void
    {
        $this->auction(['title' => 'Cheap', 'current_price' => 150]);
        $this->auction(['title' => 'Middle', 'current_price' => 300]);
        $this->auction(['title' => 'Expensive', 'current_price' => 500]);
        // Medium fixes (M15): no bids yet - the price in force is
        // the STARTING price now, so this auction is filtered by
        // 100 (excluded here) instead of being excluded by ANY
        // price filter for having a NULL current_price.
        $this->auction(['title' => 'No bids yet', 'current_price' => null, 'starting_price' => 100]);

        $response = $this->getJson('/api/v1/auctions/show?min_price=200&max_price=400');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 1);
        $this->assertEquals('Middle', $response->json('data.0.title'));
    }

    public function test_price_range_includes_no_bid_auction_by_starting_price(): void
    {
        // Medium fixes (M15): an auction with no bids and a
        // starting price INSIDE the range is now included (the old
        // current_price-only filter excluded it).
        $this->auction(['title' => 'No bids yet, in range', 'current_price' => null, 'starting_price' => 300]);
        $this->auction(['title' => 'No bids yet, out of range', 'current_price' => null, 'starting_price' => 100]);

        $response = $this->getJson('/api/v1/auctions/show?min_price=200&max_price=400');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 1);
        $this->assertEquals('No bids yet, in range', $response->json('data.0.title'));
    }

    public function test_status_filter(): void
    {
        $this->auction(['title' => 'Active one', 'status' => 'active']);
        $this->auction(['title' => 'Ended one', 'status' => 'ended']);

        $response = $this->getJson('/api/v1/auctions/show?status=ended');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 1);
        $this->assertEquals('Ended one', $response->json('data.0.title'));
    }

    public function test_ending_soon_filter(): void
    {
        $this->auction(['title' => 'Ends in 2 hours', 'status' => 'active', 'end_time' => now()->addHours(2)]);
        $this->auction(['title' => 'Ends in 2 days', 'status' => 'active', 'end_time' => now()->addDays(2)]);
        $this->auction(['title' => 'Already ended', 'status' => 'ended', 'end_time' => now()->subHour()]);

        $response = $this->getJson('/api/v1/auctions/show?ending_soon=1');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 1);
        $this->assertEquals('Ends in 2 hours', $response->json('data.0.title'));
    }

    public function test_sort_price_desc_and_price_asc(): void
    {
        $this->auction(['title' => 'Low', 'current_price' => 100]);
        $this->auction(['title' => 'High', 'current_price' => 500]);
        $this->auction(['title' => 'Mid', 'current_price' => 300]);

        $desc = $this->getJson('/api/v1/auctions/show?sort=price_desc');
        $desc->assertStatus(200);
        $this->assertEquals(['High', 'Mid', 'Low'], collect($desc->json('data'))->pluck('title')->all());

        $asc = $this->getJson('/api/v1/auctions/show?sort=price_asc');
        $asc->assertStatus(200);
        $this->assertEquals(['Low', 'Mid', 'High'], collect($asc->json('data'))->pluck('title')->all());
    }

    public function test_sort_ending_soonest(): void
    {
        $this->auction(['title' => 'Ends in 3 days', 'end_time' => now()->addDays(3)]);
        $this->auction(['title' => 'Ends in 1 hour', 'end_time' => now()->addHour()]);
        $this->auction(['title' => 'Ends in 1 day', 'end_time' => now()->addDay()]);

        $response = $this->getJson('/api/v1/auctions/show?sort=ending_soonest');

        $response->assertStatus(200);
        $this->assertEquals(
            ['Ends in 1 hour', 'Ends in 1 day', 'Ends in 3 days'],
            collect($response->json('data'))->pluck('title')->all()
        );
    }

    public function test_category_filter_still_works(): void
    {
        $category = Category::factory()->create();
        $otherCategory = Category::factory()->create();
        $this->auction(['title' => 'In category', 'category_id' => $category->id]);
        $this->auction(['title' => 'Other category', 'category_id' => $otherCategory->id]);

        $response = $this->getJson('/api/v1/auctions/show?categoryId='.$category->id);

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 1);
        $this->assertEquals('In category', $response->json('data.0.title'));
    }

    public function test_invalid_sort_value_returns_422(): void
    {
        $this->getJson('/api/v1/auctions/show?sort=bogus')->assertStatus(422);
        $this->getJson('/api/v1/auctions/show?status=bogus')->assertStatus(422);
    }
}
