<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 2-A (H1): auto-bidding (proxy bidding).
 *
 * - An auto-bid outbids a manual bidder in steps, up to its max.
 * - Two auto-bids compete until the lower max loses.
 * - The max must exceed the current price (422 otherwise), and an
 *   auto-bid on a non-active auction is rejected (422).
 * - A manual bid of current_price + 1 still works: the step
 *   applies ONLY to auto-bids, never to manual bids.
 * - Setting an auto-bid does NOT place a bid immediately (it only
 *   acts when another client bids); setting it again updates the
 *   max (200, not a duplicate row).
 *
 * NOTE: these tests were written in Wave 2-A but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class AutoBidTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function activeAuction(array $overrides = []): Auction
    {
        return Auction::factory()->create(array_merge([
            'starting_price' => 100,
            'current_price' => null,
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
            'status' => 'active',
        ], $overrides));
    }

    private function bidAs(Client $client, Auction $auction, float $amount)
    {
        Sanctum::actingAs($client, ['*'], 'site');

        return $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => $amount]
        );
    }

    private function setAutoBidAs(Client $client, Auction $auction, float $max)
    {
        Sanctum::actingAs($client, ['*'], 'site');

        return $this->postJson('/api/site/auto-bids', [
            'auction_id' => $auction->id,
            'max_amount' => $max,
        ]);
    }

    public function test_auto_bid_outbids_manual_bidder_up_to_its_max(): void
    {
        $autoBidder = $this->verifiedClient();
        $manualBidder = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->setAutoBidAs($autoBidder, $auction, 300)->assertStatus(201);

        // Setting the auto-bid placed no bid by itself.
        $this->assertDatabaseCount('bids', 0);

        // Manual 150 -> auto responds 160 (step 10 below 1000).
        $this->bidAs($manualBidder, $auction, 150)->assertStatus(201);
        $this->assertEquals(160.0, (float) $auction->fresh()->current_price);

        // Manual 200 -> auto responds 210.
        $this->bidAs($manualBidder, $auction, 200)->assertStatus(201);
        $this->assertEquals(210.0, (float) $auction->fresh()->current_price);

        // Manual 300 -> the auto-bid cannot cover 300 + 10, so the
        // manual bidder wins at 300.
        $this->bidAs($manualBidder, $auction, 300)->assertStatus(201);
        $this->assertEquals(300.0, (float) $auction->fresh()->current_price);

        $highest = Bid::where('auction_id', $auction->id)->orderByDesc('bid_value')->first();
        $this->assertEquals($manualBidder->id, $highest->client_id);

        // The auto-bidder was displaced by the final manual bid.
        $this->assertGreaterThanOrEqual(
            1,
            $autoBidder->fresh()->notifications()->where('type', \App\Notifications\OutbidNotification::class)->count()
        );
    }

    public function test_two_auto_bids_compete_until_lower_max_loses(): void
    {
        $low = $this->verifiedClient();
        $high = $this->verifiedClient();
        $manual = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->setAutoBidAs($low, $auction, 300)->assertStatus(201);
        $this->setAutoBidAs($high, $auction, 500)->assertStatus(201);

        // One manual bid triggers the whole proxy war: 160, 170,
        // ..., 300 - the higher max wins at 300.
        $this->bidAs($manual, $auction, 150)->assertStatus(201);

        $this->assertEquals(300.0, (float) $auction->fresh()->current_price);

        $highest = Bid::where('auction_id', $auction->id)->orderByDesc('bid_value')->first();
        $this->assertEquals($high->id, $highest->client_id);

        // 1 manual bid + 15 auto-bid rounds (160..300 step 10).
        $this->assertEquals(16, Bid::where('auction_id', $auction->id)->count());

        // The manual bidder and the losing auto-bidder were both
        // displaced along the way.
        $this->assertGreaterThanOrEqual(1, $manual->fresh()->notifications()->count());
        $this->assertGreaterThanOrEqual(1, $low->fresh()->notifications()->count());
    }

    public function test_auto_bid_max_must_exceed_current_price(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['current_price' => 150]);

        // Equal to / below the current price: 422.
        $this->setAutoBidAs($client, $auction, 150)->assertStatus(422);
        $this->setAutoBidAs($client, $auction, 100)->assertStatus(422);

        // Medium fixes (M22): above the price but below one full
        // step (step is 10 at price 150) is ALSO 422 - a max of
        // 151 could never place a single auto-bid round.
        $this->setAutoBidAs($client, $auction, 151)->assertStatus(422);
        $this->setAutoBidAs($client, $auction, 159)->assertStatus(422);

        // Exactly one step above (150 + 10): 201.
        $this->setAutoBidAs($client, $auction, 160)->assertStatus(201);
    }

    public function test_auto_bid_on_ended_auction_is_rejected(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['status' => 'ended']);

        $this->setAutoBidAs($client, $auction, 500)->assertStatus(422);
    }

    public function test_manual_bid_with_plus_one_still_works(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['starting_price' => 100, 'current_price' => null]);

        // No minimum increment for manual bids: +1 over the
        // starting price is accepted.
        $this->bidAs($client, $auction, 101)->assertStatus(201);
        $this->assertEquals(101.0, (float) $auction->fresh()->current_price);
    }

    public function test_setting_auto_bid_twice_updates_max_instead_of_duplicating(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->setAutoBidAs($client, $auction, 300)->assertStatus(201);
        $this->setAutoBidAs($client, $auction, 350)->assertStatus(200);

        $this->assertDatabaseCount('auto_bids', 1);
        $this->assertEquals(350.0, (float) \App\Models\AutoBid::first()->max_amount);
    }

    public function test_client_can_list_and_delete_their_auto_bids(): void
    {
        $client = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->setAutoBidAs($client, $auction, 300)->assertStatus(201);

        Sanctum::actingAs($client, ['*'], 'site');
        $this->getJson('/api/site/auto-bids')->assertStatus(200)->assertJsonCount(1, 'data');

        // Another client sees none of them.
        Sanctum::actingAs($other, ['*'], 'site');
        $this->getJson('/api/site/auto-bids')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->deleteJson("/api/site/auto-bids/{$auction->id}")->assertStatus(404);

        // The owner deletes it; a second delete is 404.
        Sanctum::actingAs($client, ['*'], 'site');
        $this->deleteJson("/api/site/auto-bids/{$auction->id}")->assertStatus(200);
        $this->deleteJson("/api/site/auto-bids/{$auction->id}")->assertStatus(404);
    }

    public function test_auto_bid_step_follows_price_tiers(): void
    {
        // Tier check via the service: <1000 -> 10, 1000-9999 -> 50,
        // 10000+ -> 100.
        $service = app(\App\Services\AutoBidService::class);

        $this->assertEquals(10.0, $service->stepFor(999.99));
        $this->assertEquals(50.0, $service->stepFor(1000));
        $this->assertEquals(50.0, $service->stepFor(9999.99));
        $this->assertEquals(100.0, $service->stepFor(10000));
        $this->assertEquals(100.0, $service->stepFor(50000));
    }
}
