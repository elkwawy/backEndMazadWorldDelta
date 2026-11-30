<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase 4: the bidding rules approved in Phase 1, as executable tests.
 *
 * - Only verified Clients may bid (auth:site guard).
 * - The amount must be strictly greater than the price in force
 *   (current_price, or starting_price when no bid exists yet).
 * - No fixed minimum increment.
 * - A successful bid creates one Bid row and updates current_price.
 *
 * NOTE: these tests were written in Phase 4 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class BiddingTest extends TestCase
{
    use RefreshDatabase;

    private function auction(array $overrides = []): Auction
    {
        return Auction::factory()->create($overrides);
    }

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    public function test_verified_client_can_bid_above_current_price(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        Sanctum::actingAs($client, ['*'], 'site');

        $response = $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        );

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.bid.bid_value', '150.00');
        $response->assertJsonPath('data.auction.current_price', '150.00');
        // Round-2 fix: the place-bid response must carry the
        // updated bids_count, or the details page shows "0 bids"
        // right after the bid (the resource only includes the key
        // when the model was loaded withCount('bids')).
        $response->assertJsonPath('data.auction.bids_count', 1);

        $this->assertDatabaseHas('bids', [
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'bid_value' => 150,
        ]);
        $this->assertEquals(150.0, (float) $auction->fresh()->current_price);
    }

    public function test_bid_must_be_strictly_greater_than_current_price(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => 150]);

        Sanctum::actingAs($client, ['*'], 'site');

        // Equal to the current price: rejected (400).
        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        )->assertStatus(400);

        // Lower than the current price: also rejected.
        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 100]
        )->assertStatus(400);

        $this->assertDatabaseCount('bids', 0);
        $this->assertEquals(150.0, (float) $auction->fresh()->current_price);
    }

    public function test_unverified_client_cannot_bid(): void
    {
        $client = Client::factory()->unverified()->create();
        $auction = $this->auction();

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        )->assertStatus(403);

        $this->assertDatabaseCount('bids', 0);
    }

    public function test_unauthenticated_caller_cannot_bid(): void
    {
        $auction = $this->auction();

        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        )->assertStatus(401);

        $this->assertDatabaseCount('bids', 0);
    }

    public function test_bid_on_missing_auction_is_404(): void
    {
        $client = $this->verifiedClient();

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson('/api/v1/auctions/Bidding/999999/place-bid', [
            'bid_amount' => 150,
        ])->assertStatus(404);
    }
}
