<?php

namespace Tests\Feature;

use App\Events\BidPlaced;
use App\Jobs\CloseExpiredAuctions;
use App\Jobs\ExpireUnpaidOrders;
use App\Jobs\RemindPaymentDeadline;
use App\Models\Auction;
use App\Models\AutoBid;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Notifications\PaymentDeadlineReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * High fixes (H1-H11) from the full project review.
 *
 * - H1: client logout works (auth:site guard) and revokes the token.
 * - H2: admin deleting a bid recalculates current_price (and
 *   winner_id on closed auctions); bids on auctions with a linked
 *   order cannot be deleted (409).
 * - H3: current_price can never change via update; starting_price
 *   / end_time / reserve_price freeze after the first bid (409);
 *   sellers edit only title/description/images of their own
 *   DRAFT auctions.
 * - H4: unverified clients cannot set auto-bids, and unverified
 *   auto-bids never fire.
 * - H5: a runner-up below the reserve price gets no order - the
 *   auction ends instead.
 * - H6: auto-bid rows are marked (is_auto_bid) and the broadcast
 *   is ONE aggregated event whose bid matches current_price.
 * - H7: 'won' only after the sale completes; 'awaiting_payment'
 *   while unpaid; my-won-auctions lists only completed wins.
 * - H8: payment-deadline reminders are sent once, in the last hour.
 * - H9: throttles on place-bid (30/min), client writes (60/min),
 *   the public contact form (3/min) and the global api limiter
 *   (60/min) - the last one was defined but never applied.
 * - H10: suspend/reject revokes the seller's tokens; non-approved
 *   sellers are locked out of seller endpoints; unverified
 *   clients are locked out of privileged client writes.
 * - H11: OTP resend has a 60s cooldown and a 5/hour cap, and no
 *   longer resets the attempt counter.
 */
class HighFixesTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function unverifiedClient(): Client
    {
        return Client::factory()->unverified()->create();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function asAdmin(): void
    {
        Sanctum::actingAs($this->admin(), ['*'], 'api');
    }

    private function asClient(Client $client): void
    {
        Sanctum::actingAs($client, ['*'], 'site');
    }

    private function asSeller(Seller $seller): void
    {
        Sanctum::actingAs($seller, ['*'], 'seller');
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

    private function expireOrders(): void
    {
        (new ExpireUnpaidOrders)->handle();
    }

    // ---- H1: client logout ----

    public function test_client_logout_returns_200_and_invalidates_token(): void
    {
        $client = $this->verifiedClient();
        $token = $client->createToken('site-token', Client::TOKEN_ABILITIES)->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/site/logout')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // In tests the application (and its cached guard
        // instances) is reused across requests in one test, so
        // the 'site' guard would keep returning the user it
        // resolved during the logout request without re-checking
        // the token. Production boots a fresh app per request,
        // where the deleted token fails the lookup. Forget the
        // guards so this request authenticates from the token
        // alone, exactly like a fresh production request.
        Auth::forgetGuards();

        // The same token is dead now.
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/site/me')
            ->assertStatus(401);
    }

    // ---- H2: admin bid deletion recalculates the price ----

    public function test_admin_delete_highest_bid_recalculates_current_price(): void
    {
        $loser = $this->verifiedClient();
        $winner = $this->verifiedClient();
        $auction = $this->activeAuction(['current_price' => 200]);

        $lowBid = $this->bidRow($auction, $loser, 150);
        $highBid = $this->bidRow($auction, $winner, 200);

        $this->asAdmin();

        $this->deleteJson("/api/v1/bids/{$highBid->id}")
            ->assertStatus(200);
        $this->assertEquals(150.0, (float) $auction->fresh()->current_price);
        $this->assertDatabaseMissing('bids', ['id' => $highBid->id]);

        $this->deleteJson("/api/v1/bids/{$lowBid->id}")
            ->assertStatus(200);
        $this->assertEquals(100.0, (float) $auction->fresh()->current_price);
    }

    public function test_admin_cannot_delete_bid_on_awaiting_payment_auction(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();

        $bid = $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $this->assertEquals('awaiting_payment', $auction->fresh()->status);

        $this->asAdmin();

        $this->deleteJson("/api/v1/bids/{$bid->id}")
            ->assertStatus(409);
        $this->assertDatabaseHas('bids', ['id' => $bid->id]);
    }

    // ---- H3: auction update guards ----

    public function test_admin_cannot_change_current_price_via_update(): void
    {
        $auction = $this->activeAuction(['current_price' => null]);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'current_price' => 999,
        ])->assertStatus(200);

        $this->assertNull($auction->fresh()->current_price);
    }

    public function test_admin_cannot_change_end_time_or_reserve_after_first_bid(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['reserve_price' => 500]);

        $this->bidRow($auction, $client, 150);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'end_time' => now()->addDays(5)->toDateTimeString(),
        ])->assertStatus(409);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'reserve_price' => 100,
        ])->assertStatus(409);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'starting_price' => 50,
        ])->assertStatus(409);

        // Nothing moved.
        $auction = $auction->fresh();
        $this->assertEquals(500.0, (float) $auction->reserve_price);
        $this->assertEquals(100.0, (float) $auction->starting_price);
    }

    public function test_seller_can_only_edit_title_description_images_on_draft(): void
    {
        $seller = Seller::factory()->approved()->create();
        $auction = Auction::factory()->create([
            'seller_id' => $seller->id,
            'status' => 'draft',
            'starting_price' => 100,
            'end_time' => now()->addDay(),
        ]);

        $this->asSeller($seller);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'title' => 'New title',
            'starting_price' => 5,
            'end_time' => now()->addDays(9)->toDateTimeString(),
            'reserve_price' => 1,
        ])->assertStatus(200);

        $auction = $auction->fresh();
        $this->assertEquals('New title', $auction->title);
        $this->assertEquals(100.0, (float) $auction->starting_price);
        $this->assertNull($auction->reserve_price);
    }

    public function test_seller_cannot_edit_active_auction(): void
    {
        $seller = Seller::factory()->approved()->create();
        $auction = $this->activeAuction(['seller_id' => $seller->id]);

        $this->asSeller($seller);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'title' => 'Hijacked title',
        ])->assertStatus(403);

        $this->assertNotEquals('Hijacked title', $auction->fresh()->title);
    }

    // ---- H4: auto-bid verification ----

    public function test_unverified_client_cannot_set_auto_bid(): void
    {
        $client = $this->unverifiedClient();
        $auction = $this->activeAuction();

        $this->asClient($client);

        $this->postJson('/api/site/auto-bids', [
            'auction_id' => $auction->id,
            'max_amount' => 300,
        ])->assertStatus(403);

        $this->assertDatabaseCount('auto_bids', 0);
    }

    public function test_unverified_auto_bid_never_fires(): void
    {
        $autoBidder = $this->verifiedClient();
        $unverified = $this->unverifiedClient();
        $manual = $this->verifiedClient();
        $auction = $this->activeAuction();

        // A verified auto-bid (max 300) and an unverified one
        // (max 500, inserted directly - the controller would
        // refuse it now, but rows created before the fix, or by
        // a client who un-verified afterwards, must never fire).
        AutoBid::create([
            'client_id' => $autoBidder->id,
            'auction_id' => $auction->id,
            'max_amount' => 300,
            'is_active' => true,
        ]);
        AutoBid::create([
            'client_id' => $unverified->id,
            'auction_id' => $auction->id,
            'max_amount' => 500,
            'is_active' => true,
        ]);

        $this->asClient($manual);
        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        )->assertStatus(201);

        // Only the verified auto-bid fired (150 -> 160).
        $this->assertEquals(160.0, (float) $auction->fresh()->current_price);
        $this->assertDatabaseMissing('bids', ['client_id' => $unverified->id]);
        $this->assertDatabaseHas('bids', [
            'client_id' => $autoBidder->id,
            'bid_value' => 160,
        ]);
    }

    // ---- H5: runner-up vs reserve price ----

    public function test_runner_up_below_reserve_ends_auction_without_order(): void
    {
        $winner = $this->verifiedClient();
        $runnerUp = $this->verifiedClient();
        $auction = $this->endedAuction(['reserve_price' => 1000]);

        $this->bidRow($auction, $runnerUp, 900);
        $this->bidRow($auction, $winner, 1100);
        $auction->update(['current_price' => 1100]);
        $this->closeAuctions();

        // Winner paid nothing: expire their order.
        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        $order->update(['payment_deadline' => now()->subMinute()]);

        $this->expireOrders();

        // 900 < reserve 1000: no runner-up order, auction ends.
        $this->assertEquals('ended', $auction->fresh()->status);
        $this->assertEquals(1, Order::where('auction_id', $auction->id)->count());
        $this->assertEquals('expired', $order->fresh()->status);
    }

    // ---- H6: auto-bid marking + aggregated broadcast ----

    public function test_auto_bid_rows_are_marked_and_broadcast_is_consistent(): void
    {
        Event::fake();

        $autoBidder = $this->verifiedClient();
        $manual = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->asClient($autoBidder);
        $this->postJson('/api/site/auto-bids', [
            'auction_id' => $auction->id,
            'max_amount' => 300,
        ])->assertStatus(201);

        $this->asClient($manual);
        $response = $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 150]
        );
        $response->assertStatus(201);

        // The HTTP response still returns the caller's OWN manual
        // bid (150), while the auction price moved to 160.
        $response->assertJsonPath('data.bid.bid_value', '150.00');
        $response->assertJsonPath('data.auction.current_price', '160.00');

        // The rows are distinguishable now.
        $this->assertDatabaseHas('bids', [
            'client_id' => $manual->id,
            'bid_value' => 150,
            'is_auto_bid' => false,
        ]);
        $this->assertDatabaseHas('bids', [
            'client_id' => $autoBidder->id,
            'bid_value' => 160,
            'is_auto_bid' => true,
        ]);

        // And the API exposes the flag.
        $this->asClient($autoBidder);
        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('data.0.is_auto_bid', true);

        // ONE aggregated event: the FINAL bid (160) matches the
        // final current_price (160), with the round count.
        Event::assertDispatched(BidPlaced::class, function (BidPlaced $event) use ($auction) {
            return $event->auction->id === $auction->id
                && (float) $event->bid->bid_value === 160.0
                && (float) $event->auction->current_price === 160.0
                && $event->autoBidRounds === 1
                && $event->bid->is_auto_bid === true;
        });
        Event::assertDispatchedTimes(BidPlaced::class, 1);
    }

    // ---- H7: 'won' only after the sale completes ----

    public function test_winner_bid_is_lost_when_order_expires_with_no_runner_up(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();

        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        $order->update(['payment_deadline' => now()->subMinute()]);

        $this->expireOrders();

        // No runner-up: the auction ended, the win never
        // materialised - the bid reads 'lost' and the auction
        // never appears in "my won auctions".
        $this->assertEquals('ended', $auction->fresh()->status);

        $this->asClient($winner);
        $this->getJson('/api/site/my-bids')
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'lost');
        $this->getJson('/api/site/my-won-auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 0);
    }

    // ---- H8: payment-deadline reminder ----

    public function test_payment_reminder_sent_once_when_deadline_within_one_hour(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();

        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        $order->update(['payment_deadline' => now()->addMinutes(30)]);

        (new RemindPaymentDeadline)->handle();

        $this->assertEquals(
            1,
            $winner->fresh()->notifications()
                ->where('type', PaymentDeadlineReminderNotification::class)->count()
        );
        $this->assertNotNull($order->fresh()->reminder_sent_at);

        // A second run never reminds the same order again.
        (new RemindPaymentDeadline)->handle();
        $this->assertEquals(
            1,
            $winner->fresh()->notifications()
                ->where('type', PaymentDeadlineReminderNotification::class)->count()
        );
    }

    public function test_no_reminder_when_deadline_is_more_than_one_hour_away(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();

        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        // Still 23 hours left: too early for the last-hour reminder.
        $order->update(['payment_deadline' => now()->addHours(23)]);

        (new RemindPaymentDeadline)->handle();

        $this->assertEquals(
            0,
            $winner->fresh()->notifications()
                ->where('type', PaymentDeadlineReminderNotification::class)->count()
        );
        $this->assertNull($order->fresh()->reminder_sent_at);
    }

    // ---- H9: throttles ----

    public function test_place_bid_burst_returns_429_after_30(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();

        $this->asClient($client);

        for ($i = 1; $i <= 30; $i++) {
            $this->postJson(
                "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
                ['bid_amount' => 100 + $i]
            )->assertStatus(201);
        }

        // The 31st bid inside a minute is throttled.
        $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => 131]
        )->assertStatus(429);
    }

    public function test_global_api_limiter_returns_429_after_60(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/v1/auctions/show')->assertStatus(200);
        }

        $this->getJson('/api/v1/auctions/show')->assertStatus(429);
    }

    public function test_contact_form_burst_returns_429_after_3(): void
    {
        $payload = [
            'name' => 'Spammer',
            'email' => 'spam@example.com',
            'message' => 'Buy my stuff.',
        ];

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/contact', $payload)->assertStatus(201);
        }

        $this->postJson('/api/v1/contact', $payload)->assertStatus(429);
    }

    // ---- H10: seller suspension + verified writes ----

    public function test_suspended_seller_token_is_revoked(): void
    {
        $seller = Seller::factory()->approved()->create();
        $token = $seller->createToken('seller-token', Seller::TOKEN_ABILITIES)->plainTextToken;

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->asAdmin();
        $this->postJson("/api/v1/sellers/{$seller->id}/suspend")
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // The old token is dead on every seller endpoint now.
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/seller/me')
            ->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/seller/auctions')
            ->assertStatus(401);
    }

    public function test_rejected_seller_token_is_revoked(): void
    {
        $seller = Seller::factory()->approved()->create();
        $token = $seller->createToken('seller-token', Seller::TOKEN_ABILITIES)->plainTextToken;

        $this->asAdmin();
        $this->postJson("/api/v1/sellers/{$seller->id}/reject")
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/seller/me')
            ->assertStatus(401);
    }

    public function test_pending_seller_cannot_use_seller_endpoints_but_can_read_me(): void
    {
        $seller = Seller::factory()->create(['status' => 'pending']);

        $this->asSeller($seller);

        $this->getJson('/api/seller/auctions')->assertStatus(403);
        $this->getJson('/api/seller/orders')->assertStatus(403);

        // /me is exempt: a pending seller must still read their
        // own status.
        $this->getJson('/api/seller/me')
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_unverified_client_cannot_use_privileged_writes_but_can_read(): void
    {
        $client = $this->unverifiedClient();
        $auction = $this->activeAuction();

        $this->asClient($client);

        $this->postJson("/api/site/watchlist/{$auction->id}")
            ->assertStatus(403);
        $this->postJson('/api/site/auto-bids', [
            'auction_id' => $auction->id,
            'max_amount' => 300,
        ])->assertStatus(403);
        $this->postJson('/api/site/price-alerts', [
            'max_price' => 500,
        ])->assertStatus(403);

        // Reads and /site/me stay open for unverified clients.
        $this->getJson('/api/site/me')->assertStatus(200);
        $this->getJson('/api/site/my-bids')->assertStatus(200);
        $this->getJson('/api/site/notifications')->assertStatus(200);
    }

    // ---- H11: OTP resend cooldown + cap ----

    public function test_resend_otp_keeps_attempts_and_enforces_cooldown(): void
    {
        Mail::fake();

        $client = Client::factory()->unverified()->create([
            'email' => 'client@example.com',
            'otp_attempts' => 2,
        ]);

        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(200);

        // The attempt counter survives the resend (it used to be
        // reset to 0, so the 5-attempt limit was per code).
        $this->assertEquals(2, $client->fresh()->otp_attempts);
        $this->assertEquals(1, $client->fresh()->otp_resend_count);

        // Immediate resend: 60-second cooldown.
        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(429);

        $this->travel(61)->seconds();

        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(200);
        $this->assertEquals(2, $client->fresh()->otp_resend_count);
    }

    public function test_resend_otp_hourly_cap_of_five(): void
    {
        Mail::fake();

        Client::factory()->unverified()->create([
            'email' => 'client@example.com',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/site/resend-otp', [
                'email' => 'client@example.com',
            ])->assertStatus(200);

            $this->travel(61)->seconds();
        }

        // Five resends in the hour: the 6th is refused.
        $this->postJson('/api/site/resend-otp', [
            'email' => 'client@example.com',
        ])->assertStatus(429);
    }
}
