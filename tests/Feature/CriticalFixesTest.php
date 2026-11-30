<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Critical fixes (see CHANGELOG-Critical-Fixes.md) - tests written
 * with the fixes, NOT executed here (no PHP/vendor in the working
 * environment when written; run `php artisan test` on staging / CI).
 *
 * C2: an auction whose highest bid is an orphan (client_id NULL -
 * legacy row, or a deleted client via nullOnDelete) still closes,
 * and never stops the close job for the other auctions in the
 * same batch.
 * C4: POST /api/register no longer exists - it used to create a
 * full admin account for anyone on the internet.
 *
 * (C1 is covered implicitly: every Feature test boots the whole
 * application, so a broken bootstrap/providers.php fails them all.
 * C3 has its own test in OrderCheckoutTest.)
 */
class CriticalFixesTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    /** An auction that already ended (end_time in the past). */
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

    /** One bid row, mirroring the fields BidService sets. */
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

    /** A legacy orphan bid: highest amount, no client attached. */
    private function orphanBidRow(Auction $auction, float $amount): Bid
    {
        return Bid::create([
            'auction_id' => $auction->id,
            'client_id' => null,
            'bid_value' => $amount,
            'name' => 'Legacy Bidder',
            'email' => 'legacy@example.com',
            'phone' => null,
            'payment_method' => null,
            'product_title' => $auction->title,
            'product_image_url' => null,
            'product_price' => $auction->starting_price,
            'is_read' => false,
        ]);
    }

    private function closeAuctions(): void
    {
        (new CloseExpiredAuctions)->handle();
    }

    public function test_public_admin_register_route_is_gone(): void
    {
        // C4: the route that let anyone create a full admin account
        // must not exist anymore - and must not create anything.
        $this->postJson('/api/register', [
            'name' => 'Hacker',
            'email' => 'hacker@example.com',
            'password' => 'password123',
        ])->assertStatus(404);

        $this->assertDatabaseMissing('users', ['email' => 'hacker@example.com']);
    }

    public function test_orphan_bid_auction_closes_and_does_not_block_other_auctions(): void
    {
        // C2: created FIRST so it sorts before the healthy auction
        // in the job's chunk - before the fix its exception aborted
        // the whole chunk and the healthy auction never closed.
        $orphanAuction = $this->endedAuction(['current_price' => 500]);
        $this->orphanBidRow($orphanAuction, 500);

        $winner = $this->verifiedClient();
        $healthyAuction = $this->endedAuction();
        $this->bidRow($healthyAuction, $winner, 200);
        $healthyAuction->update(['current_price' => 200]);

        $this->closeAuctions();

        // The orphan auction ends with NO winner and NO order.
        $this->assertEquals('ended', $orphanAuction->fresh()->status);
        $this->assertNull($orphanAuction->fresh()->winner_id);

        // The healthy auction still closed normally in the same run.
        $this->assertEquals('awaiting_payment', $healthyAuction->fresh()->status);
        $this->assertEquals($winner->id, $healthyAuction->fresh()->winner_id);
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals($winner->id, Order::first()->client_id);
    }

    public function test_orphan_highest_bid_is_ignored_in_favour_of_highest_valid_bid(): void
    {
        // C2: an orphan bid above the real bids must not win - the
        // highest bid WITH a client wins instead.
        $bidder = $this->verifiedClient();
        $auction = $this->endedAuction(['current_price' => 500]);
        $this->orphanBidRow($auction, 500);
        $this->bidRow($auction, $bidder, 150);

        $this->closeAuctions();

        $this->assertEquals('awaiting_payment', $auction->fresh()->status);
        $this->assertEquals($bidder->id, $auction->fresh()->winner_id);

        $order = Order::first();
        $this->assertNotNull($order);
        $this->assertEquals($bidder->id, $order->client_id);
        $this->assertEquals(150.0, (float) $order->amount);
    }
}
