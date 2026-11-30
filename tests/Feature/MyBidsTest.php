<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Models\Auction;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 1 (E3): "my bids" and "my won auctions".
 *
 * - GET /site/my-bids lists only the authenticated client's bids,
 *   newest first, with the auction loaded and a per-bid 'status'
 *   (leading / outbid / won / lost).
 * - GET /site/my-won-auctions lists only auctions the client won.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class MyBidsTest extends TestCase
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

    private function bidAs(Client $client, Auction $auction, float $amount)
    {
        Sanctum::actingAs($client, ['*'], 'site');

        return $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => $amount]
        );
    }

    public function test_my_bids_lists_only_own_bids_newest_first_with_status(): void
    {
        $me = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auctionOne = $this->auction(['starting_price' => 100, 'current_price' => null]);
        $auctionTwo = $this->auction(['starting_price' => 50, 'current_price' => null]);

        $this->bidAs($me, $auctionOne, 150)->assertStatus(201);
        $this->bidAs($other, $auctionOne, 200)->assertStatus(201);
        $this->bidAs($me, $auctionTwo, 75)->assertStatus(201);

        Sanctum::actingAs($me, ['*'], 'site');

        $response = $this->getJson('/api/site/my-bids');
        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('meta.total', 2);

        // Newest first: the auctionTwo bid comes first (leading),
        // then the auctionOne bid (outbid by the other client).
        $this->assertEquals($auctionTwo->id, $response->json('data.0.auction_id'));
        $this->assertEquals('leading', $response->json('data.0.status'));
        $this->assertEquals($auctionOne->id, $response->json('data.1.auction_id'));
        $this->assertEquals('outbid', $response->json('data.1.status'));
        $this->assertNotNull($response->json('data.0.auction'));
    }

    public function test_my_bids_does_not_leak_other_clients_bids(): void
    {
        $me = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($other, $auction, 150)->assertStatus(201);

        Sanctum::actingAs($me, ['*'], 'site');

        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
    }

    public function test_bid_status_becomes_won_and_lost_after_close(): void
    {
        $winner = $this->verifiedClient();
        $loser = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($loser, $auction, 150)->assertStatus(201);
        $this->bidAs($winner, $auction, 200)->assertStatus(201);

        $auction->update(['end_time' => now()->subMinute()]);
        (new CloseExpiredAuctions)->handle();

        // High fixes (H7): right after the close the order is
        // still UNPAID (awaiting_payment) - the winner's bid is
        // 'awaiting_payment', not 'won' yet. The loser is 'lost'.
        Sanctum::actingAs($winner, ['*'], 'site');
        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'awaiting_payment');

        Sanctum::actingAs($loser, ['*'], 'site');
        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'lost');

        // Once the admin confirms the payment, the auction is
        // 'completed' and the winner's bid finally reads 'won'.
        $order = \App\Models\Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);

        Sanctum::actingAs(\App\Models\User::factory()->create(['role' => 'admin']), ['*'], 'api');
        $this->postJson("/api/v1/orders/{$order->id}/mark-paid")
            ->assertStatus(200);

        Sanctum::actingAs($winner, ['*'], 'site');
        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'won');
    }

    public function test_my_won_auctions_lists_only_auctions_the_client_won(): void
    {
        $winner = $this->verifiedClient();
        $loser = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($loser, $auction, 150)->assertStatus(201);
        $this->bidAs($winner, $auction, 200)->assertStatus(201);

        $auction->update(['end_time' => now()->subMinute()]);
        (new CloseExpiredAuctions)->handle();

        // High fixes (H7): the order is still UNPAID
        // (awaiting_payment) - the winner has not really won yet,
        // so the list is empty until the payment is confirmed.
        Sanctum::actingAs($winner, ['*'], 'site');
        $this->getJson('/api/site/my-won-auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);

        $order = \App\Models\Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);

        Sanctum::actingAs(\App\Models\User::factory()->create(['role' => 'admin']), ['*'], 'api');
        $this->postJson("/api/v1/orders/{$order->id}/mark-paid")
            ->assertStatus(200);

        Sanctum::actingAs($winner, ['*'], 'site');
        $this->getJson('/api/site/my-won-auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $auction->id);

        Sanctum::actingAs($loser, ['*'], 'site');
        $this->getJson('/api/site/my-won-auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
    }

    public function test_my_bids_requires_authentication(): void
    {
        $this->getJson('/api/site/my-bids')->assertStatus(401);
        $this->getJson('/api/site/my-won-auctions')->assertStatus(401);
    }
}
