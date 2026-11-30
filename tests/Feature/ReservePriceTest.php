<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Notifications\ReserveNotMetNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wave 2-A (E6): reserve price.
 *
 * - Below the reserve: no winner, no order, auction 'ended', and
 *   every distinct bidder gets a reserve_not_met notification.
 * - At or above the reserve: the winner is picked and the order
 *   is created, exactly as without a reserve.
 * - AuctionResource exposes `reserve_met` (true when there is no
 *   reserve, or the current price reached it) and NEVER exposes
 *   the reserve_price value itself.
 *
 * NOTE: these tests were written in Wave 2-A but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class ReservePriceTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function endedAuction(array $overrides = []): Auction
    {
        return Auction::factory()->create(array_merge([
            'starting_price' => 100,
            'current_price' => null,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinute(),
            'status' => 'active',
        ], $overrides));
    }

    private function bidRow(Auction $auction, Client $client, float $amount): Bid
    {
        return Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'bid_value' => $amount,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => null,
            'payment_method' => null,
            'product_title' => $auction->title,
            'product_image_url' => null,
            'product_price' => $auction->starting_price,
            'is_read' => false,
        ]);
    }

    public function test_below_reserve_has_no_winner_no_order_and_notifies_bidders(): void
    {
        $bidder = $this->verifiedClient();
        $auction = $this->endedAuction(['reserve_price' => 500]);
        $this->bidRow($auction, $bidder, 400);
        $auction->update(['current_price' => 400]);

        (new CloseExpiredAuctions)->handle();

        $auction = $auction->fresh();
        $this->assertEquals('ended', $auction->status);
        $this->assertNull($auction->winner_id);
        $this->assertDatabaseCount('orders', 0);

        $notification = $bidder->fresh()->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertEquals(ReserveNotMetNotification::class, $notification->type);
        $this->assertEquals('reserve_not_met', $notification->data['type']);
        $this->assertEquals($auction->id, $notification->data['auction_id']);
        // The reserve value itself is never leaked in the notification.
        $this->assertArrayNotHasKey('reserve_price', $notification->data);
    }

    public function test_at_reserve_wins_and_creates_order(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction(['reserve_price' => 500]);
        $this->bidRow($auction, $winner, 500);
        $auction->update(['current_price' => 500]);

        (new CloseExpiredAuctions)->handle();

        $auction = $auction->fresh();
        $this->assertEquals('awaiting_payment', $auction->status);
        $this->assertEquals($winner->id, $auction->winner_id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals(500.0, (float) Order::first()->amount);
    }

    public function test_above_reserve_wins_and_creates_order(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction(['reserve_price' => 500]);
        $this->bidRow($auction, $winner, 600);
        $auction->update(['current_price' => 600]);

        (new CloseExpiredAuctions)->handle();

        $this->assertEquals('awaiting_payment', $auction->fresh()->status);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_reserve_met_flag_in_auction_response_and_value_never_exposed(): void
    {
        // No reserve: reserve_met is true.
        $noReserve = Auction::factory()->create(['reserve_price' => null, 'current_price' => 100]);
        $response = $this->getJson("/api/v1/auctions/showSingleAuction/{$noReserve->id}");
        $response->assertStatus(200);
        $response->assertJsonPath('data.reserve_met', true);
        $response->assertJsonMissing(['reserve_price' => 500]);

        // Below reserve: false, and the value is not in the payload.
        $below = Auction::factory()->create(['reserve_price' => 500, 'current_price' => 400]);
        $response = $this->getJson("/api/v1/auctions/showSingleAuction/{$below->id}");
        $response->assertStatus(200);
        $response->assertJsonPath('data.reserve_met', false);
        $this->assertArrayNotHasKey('reserve_price', $response->json('data'));

        // At reserve: true.
        $at = Auction::factory()->create(['reserve_price' => 500, 'current_price' => 500]);
        $this->getJson("/api/v1/auctions/showSingleAuction/{$at->id}")
            ->assertStatus(200)->assertJsonPath('data.reserve_met', true);
    }
}
