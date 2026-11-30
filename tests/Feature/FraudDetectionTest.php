<?php

namespace Tests\Feature;

use App\Jobs\ExpireUnpaidOrders;
use App\Models\Auction;
use App\Models\Client;
use App\Models\FraudFlag;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\BidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (A6): rule-based fraud detection (flags only).
 *
 * - A client placing more than 10 bids in 5 minutes gets a
 *   'bid_velocity' flag - and the 11th bid still succeeds.
 * - A fresh account (< 24h) bidding over 5000 gets a
 *   'new_account_large_bid' flag - and the bid still succeeds.
 * - A client who is also a seller (same email) bidding on their
 *   own auction gets a 'self_bidding' flag.
 * - An admin can list (with ?status= / ?rule= filters), review
 *   (with a note) and dismiss flags; non-admins get 403.
 * - Rule 4 is covered through ExpireUnpaidOrders: a client with
 *   2 expired orders gets a 'repeated_payment_failure' flag when
 *   the second order expires.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class FraudDetectionTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(array $overrides = []): Client
    {
        return Client::factory()->create(array_merge(['is_verified' => true], $overrides));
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

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*'], 'api');
    }

    public function test_bid_velocity_flags_but_bid_still_succeeds(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();

        // 11 manual bids, each strictly greater than the last.
        // The 11th bid is the first one over the 10-in-5-minutes
        // threshold, so exactly one velocity flag is created.
        for ($amount = 101; $amount <= 111; $amount++) {
            $bid = app(BidService::class)->placeBid($auction->fresh(), $client, (float) $amount);

            $this->assertNotNull($bid->id);
        }

        $this->assertDatabaseCount('bids', 11);

        $this->assertDatabaseHas('fraud_flags', [
            'client_id' => $client->id,
            'auction_id' => $auction->id,
            'rule' => 'bid_velocity',
            'status' => 'open',
        ]);
    }

    public function test_new_account_large_bid_flags_but_bid_still_succeeds(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();

        Sanctum::actingAs($client, ['*'], 'site');

        // The client was created just now (< 24h old) and 6000 is
        // over the 5000 threshold.
        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", ['bid_amount' => 6000])
            ->assertStatus(201);

        $this->assertDatabaseHas('fraud_flags', [
            'client_id' => $client->id,
            'rule' => 'new_account_large_bid',
            'status' => 'open',
        ]);

        // A small bid from the same fresh account does NOT flag.
        $otherAuction = $this->activeAuction();
        $this->postJson("/api/v1/auctions/Bidding/{$otherAuction->id}/place-bid", ['bid_amount' => 150])
            ->assertStatus(201);

        $this->assertDatabaseCount('fraud_flags', 1);
    }

    public function test_self_bidding_flags_when_client_is_also_the_seller(): void
    {
        $seller = Seller::factory()->approved()->create(['email' => 'seller@example.com']);
        $client = $this->verifiedClient(['email' => 'seller@example.com']);
        $auction = $this->activeAuction(['seller_id' => $seller->id]);

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", ['bid_amount' => 150])
            ->assertStatus(201);

        $this->assertDatabaseHas('fraud_flags', [
            'client_id' => $client->id,
            'seller_id' => $seller->id,
            'auction_id' => $auction->id,
            'rule' => 'self_bidding',
            'status' => 'open',
        ]);
    }

    public function test_no_self_bidding_flag_on_admin_auctions(): void
    {
        $seller = Seller::factory()->approved()->create(['email' => 'seller@example.com']);
        $client = $this->verifiedClient(['email' => 'seller@example.com']);
        // Admin auction: seller_id NULL, even though the client
        // happens to also be a seller.
        $auction = $this->activeAuction(['seller_id' => null]);

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", ['bid_amount' => 150])
            ->assertStatus(201);

        $this->assertDatabaseCount('fraud_flags', 0);
    }

    public function test_admin_can_list_review_and_dismiss_flags(): void
    {
        $client = $this->verifiedClient();

        $flag = FraudFlag::create([
            'client_id' => $client->id,
            'rule' => 'bid_velocity',
            'details' => ['bids_in_last_5_minutes' => 11, 'threshold' => 10],
            'status' => 'open',
        ]);

        $dismissed = FraudFlag::create([
            'client_id' => $client->id,
            'rule' => 'new_account_large_bid',
            'status' => 'open',
        ]);

        $this->asAdmin();

        $this->getJson('/api/v1/fraud-flags?rule=bid_velocity')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $flag->id);

        $this->getJson('/api/v1/fraud-flags?status=open')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2);

        $this->postJson("/api/v1/fraud-flags/{$flag->id}/review", ['admin_note' => 'Checked, bot-like pattern confirmed.'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'reviewed')
            ->assertJsonPath('data.admin_note', 'Checked, bot-like pattern confirmed.');

        $this->postJson("/api/v1/fraud-flags/{$dismissed->id}/dismiss")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'dismissed');

        // Fraud flags are admin-only.
        // Test fixes: Sanctum::actingAs() only sets the user on ONE
        // guard - the admin from asAdmin() stays cached on the 'api'
        // guard, so without this the request below would still be
        // authenticated as the admin (200) instead of 401. In
        // production this cannot happen (fresh process per request);
        // forgetting the guards makes this test behave like a real
        // client-only request.
        Auth::forgetGuards();
        Sanctum::actingAs($client, ['*'], 'site');
        $this->getJson('/api/v1/fraud-flags')->assertStatus(401);
    }

    public function test_repeated_payment_failure_flags_on_second_expiry(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();

        // Two expired orders for the same client, created directly
        // (the expiry job itself is what flags - run it).
        foreach ([100, 200] as $amount) {
            Order::create([
                'auction_id' => $auction->id,
                'client_id' => $client->id,
                'amount' => $amount,
                'commission_total' => 5,
                'commission_buyer' => 2.5,
                'commission_seller' => 2.5,
                'status' => 'pending_payment',
                'payment_deadline' => now()->subHour(),
            ]);
        }

        (new ExpireUnpaidOrders)->handle();

        $this->assertDatabaseHas('fraud_flags', [
            'client_id' => $client->id,
            'rule' => 'repeated_payment_failure',
            'status' => 'open',
        ]);

        // A third expiry does NOT duplicate the open flag.
        Order::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'amount' => 300,
            'commission_total' => 15,
            'commission_buyer' => 7.5,
            'commission_seller' => 7.5,
            'status' => 'pending_payment',
            'payment_deadline' => now()->subHour(),
        ]);

        (new ExpireUnpaidOrders)->handle();

        $this->assertEquals(
            1,
            FraudFlag::where('rule', 'repeated_payment_failure')->count()
        );
    }
}
