<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Jobs\ExpireUnpaidOrders;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use App\Notifications\AuctionWonNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 2-A (E2): winner checkout with manual payment.
 *
 * - Closing an auction with a winner creates a pending_payment
 *   order (24h deadline, commission from the settings) and parks
 *   the auction in 'awaiting_payment'; the winner notification
 *   carries the order id + payment deadline.
 * - A client sees only their own orders (another client's id is
 *   a 404); confirm-payment sets proof + reference, and is a 409
 *   once the order is no longer pending.
 * - Admin mark-paid completes the auction; admin cancel sends it
 *   back to 'ended'; both are 409 on a second call.
 * - ExpireUnpaidOrders: the runner-up gets a fresh order and the
 *   winner_id moves to them; with no runner-up the auction ends.
 * - An auction with no bids still ends with no order.
 *
 * NOTE: these tests were written in Wave 2-A but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 * They rely on QUEUE_CONNECTION=sync in phpunit.xml, so the
 * queued (ShouldQueue) notifications execute synchronously.
 */
class OrderCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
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

    private function closeAuctions(): void
    {
        (new CloseExpiredAuctions)->handle();
    }

    public function test_closing_with_winner_creates_order_and_awaits_payment(): void
    {
        $winner = $this->verifiedClient();
        $loser = $this->verifiedClient();
        $auction = $this->endedAuction();

        $this->bidRow($auction, $loser, 150);
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);

        $this->closeAuctions();

        $auction = $auction->fresh();
        $this->assertEquals('awaiting_payment', $auction->status);
        $this->assertEquals($winner->id, $auction->winner_id);

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals($winner->id, $order->client_id);
        $this->assertEquals('pending_payment', $order->status);
        $this->assertEquals(200.0, (float) $order->amount);
        // Commission at the 5% / 2.5% / 2.5% defaults.
        $this->assertEquals(10.0, (float) $order->commission_total);
        $this->assertEquals(5.0, (float) $order->commission_buyer);
        $this->assertEquals(5.0, (float) $order->commission_seller);
        $this->assertFalse((bool) $order->proof_submitted);
        $this->assertNull($order->payment_reference);
        // 24-hour deadline (within a minute of tolerance).
        $this->assertTrue($order->payment_deadline->diffInHours(now()->addHours(24), false) === 0
            || $order->payment_deadline->between(now()->addHours(23), now()->addHours(25)));

        $notification = $winner->fresh()->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertEquals(AuctionWonNotification::class, $notification->type);
        $this->assertEquals('won', $notification->data['type']);
        $this->assertEquals($order->id, $notification->data['order_id']);
        $this->assertNotNull($notification->data['payment_deadline']);
    }

    public function test_closing_with_no_bids_ends_with_no_order(): void
    {
        $auction = $this->endedAuction();

        $this->closeAuctions();

        $this->assertEquals('ended', $auction->fresh()->status);
        $this->assertNull($auction->fresh()->winner_id);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_client_lists_and_shows_only_their_own_orders(): void
    {
        $winner = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::first();
        $this->assertNotNull($order);

        Sanctum::actingAs($winner, ['*'], 'site');
        $this->getJson('/api/site/orders')->assertStatus(200)->assertJsonPath('success', true);
        $this->getJson("/api/site/orders/{$order->id}")->assertStatus(200)
            ->assertJsonPath('data.status', 'pending_payment');

        Sanctum::actingAs($other, ['*'], 'site');
        $this->getJson('/api/site/orders')->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson("/api/site/orders/{$order->id}")->assertStatus(404);
    }

    public function test_client_confirms_payment_with_reference(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::first();

        Sanctum::actingAs($winner, ['*'], 'site');

        $this->postJson("/api/site/orders/{$order->id}/confirm-payment", [
            'payment_reference' => 'TRX-12345',
        ])->assertStatus(200)->assertJsonPath('data.proof_submitted', true)
            ->assertJsonPath('data.payment_reference', 'TRX-12345');

        // Missing reference is a 422.
        $this->postJson("/api/site/orders/{$order->id}/confirm-payment", [])
            ->assertStatus(422);
    }

    public function test_admin_mark_paid_completes_auction_and_second_call_is_409(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::first();

        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->postJson("/api/v1/orders/{$order->id}/mark-paid", [])
            ->assertStatus(200)->assertJsonPath('data.status', 'paid');
        $this->assertEquals('completed', $auction->fresh()->status);
        $this->assertNotNull($order->fresh()->paid_at);

        // Already paid: 409.
        $this->postJson("/api/v1/orders/{$order->id}/mark-paid", [])->assertStatus(409);

        // And confirm-payment on a paid order is also 409.
        Sanctum::actingAs($winner, ['*'], 'site');
        $this->postJson("/api/site/orders/{$order->id}/confirm-payment", [
            'payment_reference' => 'TRX-999',
        ])->assertStatus(409);
    }

    public function test_admin_cancel_returns_auction_to_ended_and_second_call_is_409(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::first();

        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->postJson("/api/v1/orders/{$order->id}/cancel", [])
            ->assertStatus(200)->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals('ended', $auction->fresh()->status);
        $this->assertNotNull($order->fresh()->cancelled_at);

        $this->postJson("/api/v1/orders/{$order->id}/cancel", [])->assertStatus(409);
    }

    public function test_admin_can_list_orders_with_status_filter(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->getJson('/api/v1/orders?status=pending_payment')
            ->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/orders?status=paid')
            ->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/orders?status=bogus')->assertStatus(422);
    }

    public function test_expired_order_goes_to_runner_up_with_fresh_order(): void
    {
        $winner = $this->verifiedClient();
        $runnerUp = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $runnerUp, 150);
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $firstOrder = Order::first();
        $this->assertNotNull($firstOrder);

        // Simulate the 24h deadline passing.
        $firstOrder->update(['payment_deadline' => now()->subMinute()]);

        (new ExpireUnpaidOrders)->handle();

        $this->assertEquals('expired', $firstOrder->fresh()->status);
        $this->assertDatabaseCount('orders', 2);

        $secondOrder = Order::where('id', '!=', $firstOrder->id)->first();
        $this->assertEquals($runnerUp->id, $secondOrder->client_id);
        $this->assertEquals(150.0, (float) $secondOrder->amount);
        $this->assertEquals('pending_payment', $secondOrder->status);
        $this->assertTrue($secondOrder->payment_deadline->isFuture());

        $auction = $auction->fresh();
        $this->assertEquals('awaiting_payment', $auction->status);
        $this->assertEquals($runnerUp->id, $auction->winner_id);

        // The runner-up was notified with the new order data.
        $notification = $runnerUp->fresh()->notifications()
            ->where('type', AuctionWonNotification::class)->first();
        $this->assertNotNull($notification);
        $this->assertEquals($secondOrder->id, $notification->data['order_id']);

        // The expired winner got no extra notification beyond the
        // original "won" one.
        $this->assertCount(1, $winner->fresh()->notifications);
    }

    public function test_expired_order_with_no_runner_up_ends_auction(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::first();
        $order->update(['payment_deadline' => now()->subMinute()]);

        (new ExpireUnpaidOrders)->handle();

        $this->assertEquals('expired', $order->fresh()->status);
        $this->assertDatabaseCount('orders', 1);
        $this->assertEquals('ended', $auction->fresh()->status);
        // winner_id stays the original winner (documented decision).
        $this->assertEquals($winner->id, $auction->fresh()->winner_id);
    }

    public function test_expired_runner_up_does_not_ping_pong_back_to_original_winner(): void
    {
        // Critical fix C3: before the fix, the runner-up query
        // excluded only the client whose order had just expired, so
        // after the runner-up's order expired too, the original
        // winner was the highest remaining bid again and the offer
        // bounced between the same two bidders forever - the
        // auction never reached 'ended' and each round sent a new
        // (false) "you won" notification.
        $winner = $this->verifiedClient();
        $runnerUp = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $runnerUp, 150);
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $firstOrder = Order::first();
        $this->assertNotNull($firstOrder);
        $this->assertEquals($winner->id, $firstOrder->client_id);

        // Winner A does not pay: runner-up B gets a fresh order.
        $firstOrder->update(['payment_deadline' => now()->subMinute()]);
        (new ExpireUnpaidOrders)->handle();

        $secondOrder = Order::where('id', '!=', $firstOrder->id)->first();
        $this->assertNotNull($secondOrder);
        $this->assertEquals($runnerUp->id, $secondOrder->client_id);
        $this->assertEquals('pending_payment', $secondOrder->status);

        // Runner-up B does not pay either: NOBODY gets a third
        // order - the auction ends.
        $secondOrder->update(['payment_deadline' => now()->subMinute()]);
        (new ExpireUnpaidOrders)->handle();

        $this->assertDatabaseCount('orders', 2);
        $this->assertEquals('expired', $firstOrder->fresh()->status);
        $this->assertEquals('expired', $secondOrder->fresh()->status);
        $this->assertEquals('ended', $auction->fresh()->status);
        // winner_id stays the last winner (B) - documented decision.
        $this->assertEquals($runnerUp->id, $auction->fresh()->winner_id);
    }
}
