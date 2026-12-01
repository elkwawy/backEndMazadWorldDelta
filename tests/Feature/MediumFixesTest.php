<?php

namespace Tests\Feature;

use App\Events\BidPlaced;
use App\Exceptions\BidException;
use App\Http\Controllers\AnalyticsController;
use App\Jobs\CheckPriceAlerts;
use App\Jobs\CloseExpiredAuctions;
use App\Jobs\ExpireUnpaidOrders;
use App\Jobs\NotifyEndingSoonAuctions;
use App\Jobs\PublishScheduledAuctions;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Client;
use App\Models\FraudFlag;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Seller;
use App\Models\User;
use App\Models\Watchlist;
use App\Notifications\AuctionEndingSoonNotification;
use App\Notifications\PriceAlertNotification;
use App\Services\BidService;
use App\Services\FraudDetectionService;
use App\Services\OrderService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Medium fixes (M1-M29) from the full project review.
 *
 * One test (or a small group) per finding, asserting the new
 * behaviour - not just that the code exists. Findings whose
 * behaviour is already covered by an updated older test point at
 * it instead of duplicating it:
 *   - M5 partial extension + M22 one-step minimum: AntiSnipingTest
 *     / AutoBidTest (updated for the new rules);
 *   - M15 search / COALESCE price filter: AuctionSearchTest;
 *   - M22 break->continue: unreachable in practice (auto_bids.
 *     client_id is cascadeOnDelete - a deleted client takes their
 *     auto-bid with them), so the `continue` is defence in depth
 *     for rows created outside the FK; see the changelog.
 */
class MediumFixesTest extends TestCase
{
    use RefreshDatabase;

    // ---- helpers -------------------------------------------------

    private function verifiedClient(array $overrides = []): Client
    {
        return Client::factory()->create(array_merge(['is_verified' => true], $overrides));
    }

    private function admin(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => 'admin'], $overrides));
    }

    private function superAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => 'super_admin'], $overrides));
    }

    private function asClient(Client $client): void
    {
        Sanctum::actingAs($client, ['*'], 'site');
    }

    private function asAdmin(User $user): void
    {
        Sanctum::actingAs($user, ['*'], 'api');
    }

    /**
     * In a feature test the application (and therefore the auth
     * guard instances) lives for the whole test, and a Sanctum
     * guard caches the user it resolved on the first request.
     * Without this, a request made with a REVOKED token still
     * returns the cached user and the test proves nothing. In
     * production every HTTP request boots a fresh app, so the
     * guard is fresh there - this is purely a test-harness
     * reset, and it must run between two requests that use
     * different tokens (or after a logout).
     */
    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function activeAuction(array $overrides = []): Auction
    {
        return Auction::factory()->create($overrides);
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
    private function bidRow(Auction $auction, Client $client, float $amount, bool $auto = false): Bid
    {
        return Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'is_auto_bid' => $auto,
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

    // ---- M1: OTP stored hashed -----------------------------------

    public function test_m1_otp_is_stored_hashed_and_verifies(): void
    {
        $client = Client::factory()->unverified()->create([
            'email' => 'client@example.com',
        ]);

        // The stored value is a hash, never the plaintext code.
        $stored = $client->fresh()->otp;
        $this->assertNotEquals('123456', $stored);
        $this->assertTrue(Hash::check('123456', $stored));

        // The plaintext code still verifies (string and int forms).
        $this->postJson('/api/site/verify-otp', [
            'email' => 'client@example.com',
            'otp' => '123456',
        ])->assertStatus(200);

        $other = Client::factory()->unverified()->create([
            'email' => 'other@example.com',
        ]);
        $this->postJson('/api/site/verify-otp', [
            'email' => 'other@example.com',
            'otp' => 123456,
        ])->assertStatus(200);

        // A wrong code is still 400 and counts an attempt.
        $third = Client::factory()->unverified()->create([
            'email' => 'third@example.com',
        ]);
        $this->postJson('/api/site/verify-otp', [
            'email' => 'third@example.com',
            'otp' => 999999,
        ])->assertStatus(400);
        $this->assertEquals(1, $third->fresh()->otp_attempts);
    }

    public function test_m1_register_stores_hashed_otp(): void
    {
        Mail::fake();

        $this->postJson('/api/site/register', [
            'name' => 'New Client',
            'email' => 'newclient@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(201);

        $stored = Client::where('email', 'newclient@example.com')->first()->otp;
        $this->assertNotNull($stored);
        // A bcrypt hash, not a 6-digit code.
        $this->assertTrue(str_starts_with($stored, '$2y$'));
    }

    // ---- M2: commission rounding is exact -----------------------

    public function test_m2_commission_buyer_plus_seller_equals_total(): void
    {
        $service = app(OrderService::class);

        // 333.33 at 5% / 2.5% / 2.5%: the old independent rounding
        // gave total 16.67, buyer 8.33, seller 8.33 (sum 16.66).
        $c = $service->commissionFor(333.33);
        $this->assertEquals(16.67, $c['total']);
        $this->assertEquals(8.33, $c['buyer']);
        $this->assertEquals(8.34, $c['seller']);
        $this->assertEquals($c['total'], round($c['buyer'] + $c['seller'], 2));

        // A round case stays exact too.
        $c = $service->commissionFor(10000);
        $this->assertEquals(500.0, $c['total']);
        $this->assertEquals(250.0, $c['buyer']);
        $this->assertEquals(250.0, $c['seller']);
    }

    // ---- M3: order stores its commission percents ---------------

    public function test_m3_runner_up_order_reuses_original_percents(): void
    {
        // Close the auction under a 10% / 6% / 4% commission.
        PlatformSetting::set('commission_total_percent', '10');
        PlatformSetting::set('commission_buyer_percent', '6');
        PlatformSetting::set('commission_seller_percent', '4');

        $winner = $this->verifiedClient();
        $runnerUp = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $runnerUp, 150);
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);

        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNotNull($order);
        $this->assertEquals(10.0, (float) $order->commission_total_percent);
        $this->assertEquals(6.0, (float) $order->commission_buyer_percent);
        $this->assertEquals(4.0, (float) $order->commission_seller_percent);
        $this->assertEquals(20.0, (float) $order->commission_total);

        // The commission model changes BEFORE the expiry.
        PlatformSetting::set('commission_total_percent', '5');
        PlatformSetting::set('commission_buyer_percent', '2.5');
        PlatformSetting::set('commission_seller_percent', '2.5');

        $order->update(['payment_deadline' => now()->subMinute()]);
        (new ExpireUnpaidOrders)->handle();

        // The runner-up order still uses the ORIGINAL 10/6/4.
        $runnerOrder = Order::where('auction_id', $auction->id)
            ->where('client_id', $runnerUp->id)->first();
        $this->assertNotNull($runnerOrder);
        $this->assertEquals(10.0, (float) $runnerOrder->commission_total_percent);
        $this->assertEquals(6.0, (float) $runnerOrder->commission_buyer_percent);
        $this->assertEquals(4.0, (float) $runnerOrder->commission_seller_percent);
        $this->assertEquals(15.0, (float) $runnerOrder->commission_total);
        $this->assertEquals(9.0, (float) $runnerOrder->commission_buyer);
        $this->assertEquals(6.0, (float) $runnerOrder->commission_seller);
    }

    // ---- M4: deadline checks + 15-minute expiry -----------------

    public function test_m4_confirm_payment_and_mark_paid_refuse_after_deadline(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertEquals('pending_payment', $order->status);

        // The deadline passed, but the expiry job has not swept it yet.
        $order->update(['payment_deadline' => now()->subMinute()]);

        $this->asClient($winner);
        $this->postJson("/api/site/orders/{$order->id}/confirm-payment", [
            'payment_reference' => 'REF-1',
        ])->assertStatus(409);

        $this->asAdmin($this->admin());
        $this->postJson("/api/v1/orders/{$order->id}/mark-paid")
            ->assertStatus(409);
    }

    public function test_m4_expire_unpaid_orders_runs_every_15_minutes(): void
    {
        Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertStringContainsString('ExpireUnpaidOrders', $output);
        $this->assertStringContainsString('*/15 * * * *', $output);
    }

    // ---- M5: anti-sniping in seconds + partial extension --------

    public function test_m5_bid_5m30s_before_end_does_not_extend(): void
    {
        $this->travelTo(now());
        $client = $this->verifiedClient();
        $auction = $this->activeAuction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addSeconds(330), // 5m30s
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);
        $originalEnd = $auction->end_time->copy();

        $this->asClient($client);
        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", [
            'bid_amount' => 150,
        ])->assertStatus(201);

        // 330 seconds is OUTSIDE the 300-second window: the old
        // diffInMinutes() read it as "5 minutes" and extended.
        $fresh = $auction->fresh();
        $this->assertTrue($fresh->end_time->equalTo($originalEnd));
        $this->assertEquals(0, $fresh->total_extended_minutes);
    }

    public function test_m5_bid_exactly_at_end_time_extends_instead_of_rejecting(): void
    {
        $this->travelTo(now());
        $client = $this->verifiedClient();
        $auction = $this->activeAuction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now(), // exactly now (frozen time)
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);

        $this->asClient($client);
        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", [
            'bid_amount' => 150,
        ])->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertEquals(5, $fresh->total_extended_minutes);
        $this->assertTrue($fresh->end_time->gt(now()));
    }

    public function test_m5_bid_past_end_time_is_rejected_even_with_extension_left(): void
    {
        $frozen = now();
        $this->travelTo($frozen);
        $client = $this->verifiedClient();
        $auction = $this->activeAuction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => $frozen,
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);

        // Two seconds past the end: no grace beyond the end second.
        $this->travel(2)->seconds();

        $this->asClient($client);
        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", [
            'bid_amount' => 150,
        ])->assertStatus(403);
    }

    public function test_m5_bid_at_end_time_with_cap_reached_is_rejected(): void
    {
        $this->travelTo(now());
        $client = $this->verifiedClient();
        $auction = $this->activeAuction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now(),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 30, // cap fully used
        ]);

        // At the end second but nothing left to extend with: the
        // auction is over.
        $this->asClient($client);
        $this->postJson("/api/v1/auctions/Bidding/{$auction->id}/place-bid", [
            'bid_amount' => 150,
        ])->assertStatus(403);
    }

    // ---- M6: fraud thresholds, dedupe, email normalisation ------

    public function test_m6_velocity_flag_is_created_once_despite_repeated_trips(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();
        $service = app(FraudDetectionService::class);

        // 11 manual bids in 5 minutes trip the velocity rule.
        for ($i = 0; $i < 11; $i++) {
            $bid = $this->bidRow($auction, $client, 100 + $i);
            $service->checkBid($client, $auction, 100 + $i, $bid->id);
        }

        $this->assertDatabaseCount('fraud_flags', 1);
        $this->assertEquals('bid_velocity', FraudFlag::first()->rule);

        // Tripping it again does NOT create a second open flag.
        for ($i = 11; $i < 14; $i++) {
            $bid = $this->bidRow($auction, $client, 100 + $i);
            $service->checkBid($client, $auction, 100 + $i, $bid->id);
        }

        $this->assertDatabaseCount('fraud_flags', 1);
    }

    public function test_m6_auto_bid_rows_do_not_count_toward_velocity(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();
        $service = app(FraudDetectionService::class);

        // 11 AUTO-bid rows: system reactions, not bot behaviour.
        for ($i = 0; $i < 11; $i++) {
            $bid = $this->bidRow($auction, $client, 100 + $i, true);
            $service->checkBid($client, $auction, 100 + $i, $bid->id);
        }

        $this->assertDatabaseCount('fraud_flags', 0);
    }

    public function test_m6_velocity_threshold_comes_from_platform_settings(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();
        $service = app(FraudDetectionService::class);

        PlatformSetting::set('fraud_velocity_threshold', '3');

        for ($i = 0; $i < 4; $i++) {
            $bid = $this->bidRow($auction, $client, 100 + $i);
            $service->checkBid($client, $auction, 100 + $i, $bid->id);
        }

        $this->assertDatabaseCount('fraud_flags', 1);

        // Back at the default (10), 4 bids flag nobody.
        PlatformSetting::set('fraud_velocity_threshold', '10');
        $other = $this->verifiedClient();

        for ($i = 0; $i < 4; $i++) {
            $bid = $this->bidRow($auction, $other, 100 + $i);
            $service->checkBid($other, $auction, 100 + $i, $bid->id);
        }

        $this->assertDatabaseCount('fraud_flags', 1);
    }

    public function test_m6_self_bidding_matches_emails_case_insensitively(): void
    {
        $seller = Seller::factory()->create(['email' => 'Seller@Example.com']);
        $auction = $this->activeAuction(['seller_id' => $seller->id]);
        // Same address, different case - registered directly so no
        // normalisation runs on the way in.
        $client = $this->verifiedClient(['email' => 'seller@example.com']);

        app(FraudDetectionService::class)->checkBid($client, $auction, 100);

        $this->assertDatabaseHas('fraud_flags', [
            'client_id' => $client->id,
            'rule' => 'self_bidding',
        ]);

        // A different client on the same auction is not flagged.
        $other = $this->verifiedClient(['email' => 'other@example.com']);
        app(FraudDetectionService::class)->checkBid($other, $auction, 100);

        $this->assertDatabaseCount('fraud_flags', 1);
    }

    // ---- M7: N+1 fixed (query counts + behaviour) ---------------

    public function test_m7_auction_list_runs_a_bounded_number_of_queries(): void
    {
        $client = $this->verifiedClient();
        $a1 = $this->activeAuction();
        $this->activeAuction();
        $this->activeAuction();
        Watchlist::create(['client_id' => $client->id, 'auction_id' => $a1->id]);

        $this->asClient($client);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson('/api/v1/auctions/show?per_page=15');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 3);
        // 3 queries measured (count, main incl. bids_count +
        // is_watched subselects, categories) - the bound leaves
        // room for the winner/seller eager loads when present.
        // Before the fix this was one EXISTS query per auction on
        // top of the rest.
        $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));

        // And the watch state is still correct per auction.
        $data = collect($response->json('data'))->keyBy('id');
        $this->assertTrue($data[$a1->id]['is_watched']);
        $this->assertFalse($data->except($a1->id)->first()['is_watched']);
    }

    public function test_m7_my_bids_runs_a_bounded_number_of_queries(): void
    {
        $client = $this->verifiedClient();
        $a1 = $this->activeAuction();
        $a2 = $this->activeAuction();
        $this->bidRow($a1, $client, 150);
        $this->bidRow($a2, $client, 200);
        $a1->update(['current_price' => 150]);
        $a2->update(['current_price' => 200]);

        $this->asClient($client);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson('/api/site/my-bids');

        $response->assertStatus(200);
        // 5 queries measured (count, bids, auctions, paid orders,
        // latest-bid-ids) - before the fix the status() call cost
        // up to two queries PER bid.
        $this->assertLessThanOrEqual(8, count(DB::getQueryLog()));

        // Statuses are still right: both bids are leading.
        $this->assertEquals('leading', $response->json('data.0.status'));
        $this->assertEquals('leading', $response->json('data.1.status'));
    }

    // ---- M8: all file handling through FileUploadService --------

    public function test_m8_category_photo_update_deletes_old_file_after_saving(): void
    {
        Storage::fake('public');
        $this->asAdmin($this->admin());

        $this->postJson('/api/v1/category/create', [
            'name' => 'Cars',
            'photo' => UploadedFile::fake()->image('old.jpg'),
        ])->assertStatus(201);

        $category = Category::first();
        $oldPhoto = $category->getRawOriginal('photo');
        Storage::disk('public')->assertExists($oldPhoto);

        $this->postJson("/api/v1/category/update/{$category->id}", [
            'photo' => UploadedFile::fake()->image('new.jpg'),
        ])->assertStatus(200);

        $newPhoto = $category->fresh()->getRawOriginal('photo');
        $this->assertNotEquals($oldPhoto, $newPhoto);
        Storage::disk('public')->assertExists($newPhoto);
        Storage::disk('public')->assertMissing($oldPhoto);
    }

    public function test_m8_failed_auction_create_deletes_uploaded_files(): void
    {
        Storage::fake('public');
        $this->asAdmin($this->admin());
        $category = Category::factory()->create();

        try {
            Auction::creating(function () {
                throw new \Exception('simulated DB failure');
            });

            $this->postJson('/api/v1/auctions/create', [
                'title' => 'Boom',
                'description' => 'Will fail after upload',
                'paymentLink' => 'https://example.com/pay',
                'images' => [UploadedFile::fake()->image('a.jpg')],
                'starting_price' => 100,
                'category_id' => $category->id,
                'start_time' => now()->addHour()->toDateTimeString(),
                'end_time' => now()->addDay()->toDateTimeString(),
            ])->assertStatus(500);

            // No orphan files left on the disk.
            $this->assertEmpty(Storage::disk('public')->allFiles('auctions'));
        } finally {
            Auction::flushEventListeners();
        }
    }

    // ---- M9: wider alert windows --------------------------------

    public function test_m9_price_alerts_catch_auctions_created_during_an_outage(): void
    {
        $client = $this->verifiedClient();
        $category = Category::factory()->create();

        $this->asClient($client);
        $this->postJson('/api/site/price-alerts', [
            'category_id' => $category->id,
            'max_price' => 500,
        ])->assertStatus(201);

        // Created 20 hours ago - outside the old 1-hour window.
        $auction = $this->activeAuction([
            'category_id' => $category->id,
            'starting_price' => 300,
            'current_price' => null,
        ]);
        $auction->created_at = now()->subHours(20);
        $auction->save();

        (new CheckPriceAlerts)->handle();

        $this->assertTrue($client->notifications()
            ->where('type', PriceAlertNotification::class)
            ->get()
            ->contains(fn ($n) => ($n->data['auction_id'] ?? null) == $auction->id));

        // And the wider window still never double-notifies.
        (new CheckPriceAlerts)->handle();
        $this->assertEquals(1, $client->notifications()
            ->where('type', PriceAlertNotification::class)->count());
    }

    public function test_m9_ending_soon_catches_auctions_whose_last_hour_passed(): void
    {
        $client = $this->verifiedClient();
        // Ended 2 hours ago but still 'active' (the close job never
        // ran during the outage) - outside the old (now, now+1h]
        // window, inside the new 24h-back window.
        $auction = $this->activeAuction(['end_time' => now()->subHours(2)]);

        $this->asClient($client);
        $this->postJson("/api/site/watchlist/{$auction->id}")->assertStatus(201);

        (new NotifyEndingSoonAuctions)->handle();

        $this->assertTrue($client->notifications()
            ->where('type', AuctionEndingSoonNotification::class)
            ->get()
            ->contains(fn ($n) => ($n->data['auction_id'] ?? null) == $auction->id));

        // Still no duplicate on a second run.
        (new NotifyEndingSoonAuctions)->handle();
        $this->assertEquals(1, $client->notifications()
            ->where('type', AuctionEndingSoonNotification::class)->count());
    }

    // ---- M10: password minimum 8 everywhere ---------------------

    public function test_m10_client_register_rejects_6_char_password(): void
    {
        Mail::fake();

        $this->postJson('/api/site/register', [
            'name' => 'Short Pass',
            'email' => 'short@example.com',
            'password' => '123456',
            'password_confirmation' => '123456',
        ])->assertStatus(422);

        $this->postJson('/api/site/register', [
            'name' => 'Good Pass',
            'email' => 'good@example.com',
            'password' => '12345678',
            'password_confirmation' => '12345678',
        ])->assertStatus(201);
    }

    public function test_m10_user_create_requires_password_confirmation(): void
    {
        $this->asAdmin($this->superAdmin());

        $this->postJson('/api/v1/users/create', [
            'name' => 'No Confirm',
            'email' => 'noconfirm@example.com',
            'password' => 'password123',
        ])->assertStatus(422);

        $this->postJson('/api/v1/users/create', [
            'name' => 'Confirmed',
            'email' => 'confirmed@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(201);
    }

    // ---- M11: middlewares return the envelope -------------------

    public function test_m11_forbidden_middlewares_return_the_envelope(): void
    {
        // A staff admin on the super_admin-only settings routes.
        $this->asAdmin($this->admin());
        $this->getJson('/api/v1/settings')
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null)
            ->assertJsonStructure(['success', 'message', 'data']);

        // A non-admin user on an admin route.
        $member = User::factory()->create(['role' => 'member']);
        $this->asAdmin($member);
        $client = $this->verifiedClient();
        $this->getJson("/api/v1/clients/{$client->id}")
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', null);
    }

    // ---- M12: end_time > start_time on partial updates ----------

    public function test_m12_partial_update_rejects_end_before_start(): void
    {
        $auction = $this->activeAuction([
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ]);
        $this->asAdmin($this->admin());

        // Only end_time sent, before the STORED start_time.
        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'end_time' => now()->subHours(2)->toDateTimeString(),
        ])->assertStatus(422);

        // Only start_time sent, after the STORED end_time.
        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'start_time' => now()->addDays(2)->toDateTimeString(),
        ])->assertStatus(422);

        // A valid move still works.
        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'end_time' => now()->addDays(2)->toDateTimeString(),
        ])->assertStatus(200);
    }

    // ---- M13: images are a JSON column --------------------------

    public function test_m13_images_are_stored_as_json_and_read_as_urls(): void
    {
        Storage::fake('public');
        $this->asAdmin($this->admin());
        $category = Category::factory()->create();

        $response = $this->postJson('/api/v1/auctions/create', [
            'title' => 'JSON images',
            'description' => 'Two images',
            'paymentLink' => 'https://example.com/pay',
            'images' => [
                UploadedFile::fake()->image('one.jpg'),
                UploadedFile::fake()->image('two.jpg'),
            ],
            'starting_price' => 100,
            'category_id' => $category->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDay()->toDateTimeString(),
        ]);

        $response->assertStatus(201);
        $this->assertCount(2, $response->json('data.images'));
        $this->assertStringContainsString('auctions/', $response->json('data.images.0'));

        // The column holds a JSON array, not a comma string.
        $raw = DB::table('auctions')->where('id', $response->json('data.id'))->value('images');
        $this->assertStringStartsWith('[', $raw);
        $this->assertCount(2, json_decode($raw, true));
    }

    public function test_m13_legacy_comma_string_still_reads(): void
    {
        // A row the migration never converted (staging DB that
        // skipped it, or a raw insert): the accessor falls back
        // to the comma-separated read.
        $auction = $this->activeAuction();
        DB::table('auctions')->where('id', $auction->id)->update([
            'images' => 'legacy/a.jpg,legacy/b.jpg',
        ]);

        $fresh = Auction::find($auction->id);
        $this->assertCount(2, $fresh->images);
        $this->assertEquals(['legacy/a.jpg', 'legacy/b.jpg'], $fresh->storedImagePaths());
    }

    // ---- M14: no phantom fillable fields ------------------------

    public function test_m14_category_has_no_description_column_or_fillable(): void
    {
        $this->assertFalse(Schema::hasColumn('categories', 'description'));

        $category = Category::create([
            'name' => 'No desc',
            'description' => 'silently ignored, not stored',
            'photo' => 'x.jpg',
        ]);

        $this->assertNull($category->getAttribute('description'));
        $this->assertDatabaseHas('categories', ['name' => 'No desc']);
    }

    // ---- M16: DB guarantees -------------------------------------

    public function test_m16_winner_selection_and_price_alert_indexes_exist(): void
    {
        $indexes = collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'index'"))
            ->pluck('name')->all();

        $this->assertContains('bids_auction_amount_created_idx', $indexes);
        $this->assertContains('price_alerts_client_category_price_idx', $indexes);
    }

    public function test_m16_expired_order_stamps_expired_at(): void
    {
        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertNull($order->expired_at);

        $order->update(['payment_deadline' => now()->subMinute()]);
        (new ExpireUnpaidOrders)->handle();

        $this->assertEquals('expired', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->expired_at);
    }

    public function test_m16_starting_price_cannot_be_null(): void
    {
        // Migration 000028 backfilled NULLs and made the column
        // NOT NULL on every driver.
        $this->expectException(QueryException::class);
        Auction::factory()->create(['starting_price' => null]);
    }

    public function test_m16_check_constraints_are_defined_for_mysql(): void
    {
        // SQLite cannot ADD a CHECK to an existing table, so the
        // migration adds them MySQL-only and the app enforces the
        // same rules (see M12). This asserts the DDL is present in
        // the migration, so staging actually gets the constraints.
        $migration = file_get_contents(
            base_path('database/migrations/2026_11_25_000028_add_medium_db_guarantees.php')
        );

        $this->assertStringContainsString('CHECK (`end_time` > `start_time`)', $migration);
        $this->assertStringContainsString('CHECK (`reserve_price` >= 0)', $migration);
        $this->assertStringContainsString('CHECK (`starting_price` >= 0)', $migration);
        $this->assertStringContainsString('CHECK (`bid_value` > 0)', $migration);
        $this->assertStringContainsString("->foreign('reviewed_by')", $migration);
    }

    // ---- M17: logout deletes only the current token -------------

    public function test_m17_client_logout_keeps_other_sessions(): void
    {
        $client = $this->verifiedClient();
        $tokenA = $client->createToken('device-a', Client::TOKEN_ABILITIES)->plainTextToken;
        $tokenB = $client->createToken('device-b', Client::TOKEN_ABILITIES)->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$tokenA])
            ->postJson('/api/site/logout')
            ->assertStatus(200);

        $this->assertEquals(1, $client->fresh()->tokens()->count());
        $this->assertTrue($client->fresh()->tokens()->where('name', 'device-b')->exists());

        // The other session still works (fresh guard: the token
        // itself is validated, not the cached user).
        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$tokenB])
            ->getJson('/api/site/me')
            ->assertStatus(200);
    }

    public function test_m17_logout_all_revokes_every_token(): void
    {
        $client = $this->verifiedClient();
        $tokenA = $client->createToken('device-a', Client::TOKEN_ABILITIES)->plainTextToken;
        $tokenB = $client->createToken('device-b', Client::TOKEN_ABILITIES)->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$tokenA])
            ->postJson('/api/site/logout-all')
            ->assertStatus(200);

        $this->assertEquals(0, $client->fresh()->tokens()->count());

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$tokenB])
            ->getJson('/api/site/me')
            ->assertStatus(401);
    }

    public function test_m17_admin_logout_all_revokes_every_token(): void
    {
        $admin = $this->admin();
        $tokenA = $admin->createToken('a', User::TOKEN_ABILITIES)->plainTextToken;
        $tokenB = $admin->createToken('b', User::TOKEN_ABILITIES)->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$tokenA])
            ->postJson('/api/logout-all')
            ->assertStatus(200);

        $this->assertEquals(0, $admin->fresh()->tokens()->count());

        // The other admin session is dead too.
        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$tokenB])
            ->getJson('/api/v1/orders')
            ->assertStatus(401);
    }

    // ---- M18: resend-otp never leaks + seller broadcast ---------

    public function test_m18_resend_otp_always_answers_200_generic(): void
    {
        Mail::fake();

        // Unknown email: 200, not 404.
        $this->postJson('/api/site/resend-otp', ['email' => 'nobody@example.com'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        // Verified account: 200 too (no "already verified" leak).
        $verified = $this->verifiedClient(['email' => 'verified@example.com']);
        $this->postJson('/api/site/resend-otp', ['email' => 'verified@example.com'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_m18_seller_can_authorize_broadcast_channel(): void
    {
        // Same signing-broadcaster setup as BroadcastAuthTest.
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
        ]);
        require base_path('routes/channels.php');

        $seller = Seller::factory()->create(['status' => 'approved']);
        $auction = $this->activeAuction(['seller_id' => $seller->id]);

        Sanctum::actingAs($seller, ['*'], 'seller');

        $this->postJson('/broadcasting/auth', [
            'channel_name' => 'private-auction.'.$auction->id,
            'socket_id' => '123.456',
        ])->assertStatus(200)->assertJsonStructure(['auth']);
    }

    // ---- M19: analytics cache invalidation ----------------------

    public function test_m19_mark_paid_clears_the_analytics_cache(): void
    {
        $this->asAdmin($this->admin());
        $this->getJson('/api/v1/analytics/overview')->assertStatus(200);
        $this->assertTrue(Cache::has(AnalyticsController::CACHE_KEY));

        $winner = $this->verifiedClient();
        $auction = $this->endedAuction();
        $this->bidRow($auction, $winner, 200);
        $auction->update(['current_price' => 200]);
        $this->closeAuctions();

        $order = Order::where('auction_id', $auction->id)->first();
        $this->assertTrue(app(OrderService::class)->markPaid($order));

        // The cache is gone, so the next overview recomputes.
        $this->assertFalse(Cache::has(AnalyticsController::CACHE_KEY));
        $this->getJson('/api/v1/analytics/overview')
            ->assertStatus(200)
            ->assertJsonPath('data.revenue.paid_orders_total', 200);
    }

    // ---- M20: verification re-checked inside the transaction ----

    public function test_m20_stale_verified_client_cannot_bid_after_unverify(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction(['starting_price' => 100]);

        // The object the caller holds still says verified...
        $staleClient = Client::find($client->id);
        $this->assertTrue((bool) $staleClient->is_verified);

        // ...but the DB row was unverified a moment ago.
        // (Low fixes, L9: is_verified is internal-only now,
        // not $fillable - the unverify must use forceFill(),
        // the old update() would silently drop it and the row
        // would stay verified, so the bid would succeed.)
        $client->forceFill(['is_verified' => false])->save();

        try {
            app(BidService::class)->placeBid($auction, $staleClient, 150);
            $this->fail('A bid from an unverified client must be rejected');
        } catch (BidException $e) {
            $this->assertEquals(403, $e->status());
        }

        $this->assertDatabaseCount('bids', 0);
    }

    // ---- M21: NULL prices count as 0 ----------------------------

    public function test_m21_zero_floor_rejects_zero_and_accepts_positive(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction([
            'starting_price' => 0,
            'current_price' => null,
        ]);

        // Floor is 0: a zero bid is not "higher than the price".
        try {
            app(BidService::class)->placeBid($auction, $client, 0);
            $this->fail('A zero bid on a zero floor must be rejected');
        } catch (BidException $e) {
            $this->assertEquals(400, $e->status());
        }

        $bid = app(BidService::class)->placeBid($auction, $client, 1);
        $this->assertEquals(1.0, (float) $bid->bid_value);
    }

    // ---- M23: unused broadcast channel deleted ------------------

    public function test_m23_default_user_channel_is_gone(): void
    {
        $channels = file_get_contents(base_path('routes/channels.php'));

        // The registration itself must be gone (the comment above
        // it still mentions the name, explaining the deletion).
        $this->assertStringNotContainsString("Broadcast::channel('App.Models.User", $channels);
        $this->assertStringContainsString("Broadcast::channel('auction.{auctionId}'", $channels);
    }

    // ---- M24: scheduled publish is locked -----------------------

    public function test_m24_publish_job_publishes_ready_and_skips_unready(): void
    {
        $ready = $this->activeAuction([
            'status' => 'scheduled',
            'published_at' => now()->subMinute(),
            'start_time' => now()->subHour(),
        ]);
        $notReady = $this->activeAuction([
            'status' => 'scheduled',
            'published_at' => now()->subMinute(),
            'start_time' => now()->addHour(),
        ]);

        (new PublishScheduledAuctions)->handle();

        $this->assertEquals('active', $ready->fresh()->status);
        $this->assertEquals('scheduled', $notReady->fresh()->status);
    }

    // ---- M25: seller logout -------------------------------------

    public function test_m25_seller_logout_revokes_current_token_only(): void
    {
        $seller = Seller::factory()->create(['status' => 'approved']);
        $tokenA = $seller->createToken('a', Seller::TOKEN_ABILITIES)->plainTextToken;
        $tokenB = $seller->createToken('b', Seller::TOKEN_ABILITIES)->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$tokenA])
            ->postJson('/api/seller/logout')
            ->assertStatus(200);

        $this->assertEquals(1, $seller->fresh()->tokens()->count());

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$tokenA])
            ->getJson('/api/seller/me')
            ->assertStatus(401);

        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$tokenB])
            ->getJson('/api/seller/me')
            ->assertStatus(200);
    }

    // ---- M26: no client_id in the broadcast ---------------------

    public function test_m26_broadcast_payload_has_no_client_id(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->activeAuction();
        $bid = $this->bidRow($auction, $client, 150);
        $auction->update(['current_price' => 150]);

        $payload = (new BidPlaced($bid->fresh(), $auction->fresh(), 0))->broadcastWith();

        $this->assertArrayNotHasKey('client_id', $payload);
        $this->assertEquals($bid->id, $payload['bid_id']);
        $this->assertEquals(150.0, $payload['bid_amount']);
        $this->assertEquals(150.0, $payload['current_price']);
        $this->assertArrayHasKey('is_auto_bid', $payload);
        $this->assertArrayHasKey('auto_bid_rounds', $payload);
    }

    // ---- M27: last super admin guard under lock -----------------

    public function test_m27_last_super_admin_cannot_be_demoted_or_deleted(): void
    {
        $first = $this->superAdmin();
        $second = $this->superAdmin();
        $this->asAdmin($first);

        // Demoting one of two is fine.
        $this->postJson("/api/v1/users/update/{$second->id}", ['role' => 'admin'])
            ->assertStatus(200);

        // Demoting the last one is refused.
        $this->postJson("/api/v1/users/update/{$first->id}", ['role' => 'admin'])
            ->assertStatus(409);

        // Deleting the last one is refused too.
        $this->deleteJson("/api/v1/users/delete/{$first->id}")
            ->assertStatus(409);

        $this->assertDatabaseHas('users', ['id' => $first->id]);
    }

    // ---- M28: password reset flow -------------------------------

    private function resetFlow(string $forgotUrl, string $resetUrl, string $email, string $type, string $meUrl, callable $makeUser): void
    {
        Notification::fake();

        $user = $makeUser();

        // Forgot: always 200, even for an unknown email.
        $this->postJson($forgotUrl, ['email' => 'nobody@example.com'])
            ->assertStatus(200);

        $this->postJson($forgotUrl, ['email' => $email])
            ->assertStatus(200);

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use (&$token) {
            $token = $notification->token;

            return true;
        });
        $this->assertNotNull($token);

        // The reset link points at the frontend with the actor type.
        $mail = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user, &$mail) {
            $mail = $notification->toMail($user);

            return true;
        });
        $this->assertStringContainsString('/reset-password?token=', $mail->actionUrl);
        $this->assertStringContainsString('type='.$type, $mail->actionUrl);

        // A wrong token is 400.
        $this->postJson($resetUrl, [
            'token' => 'wrong-token',
            'email' => $email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertStatus(400);

        // A session token created before the reset dies with it.
        $oldToken = $user->createToken('before-reset', User::TOKEN_ABILITIES)->plainTextToken;

        $this->postJson($resetUrl, [
            'token' => $token,
            'email' => $email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertStatus(200);

        $this->assertTrue(Hash::check('newpassword123', $user->fresh()->password));
        $this->assertEquals(0, $user->fresh()->tokens()->count());

        // The old token is dead.
        $this->forgetAuth();
        $this->withHeaders(['Authorization' => 'Bearer '.$oldToken])
            ->getJson($meUrl)
            ->assertStatus(401);
    }

    public function test_m28_admin_password_reset_flow(): void
    {
        $this->resetFlow(
            '/api/forgot-password',
            '/api/reset-password',
            'admin@example.com',
            'admin',
            '/api/v1/orders',
            fn () => User::factory()->create([
                'email' => 'admin@example.com',
                'password' => Hash::make('oldpassword123'),
            ])
        );
    }

    public function test_m28_client_password_reset_flow(): void
    {
        $this->resetFlow(
            '/api/site/forgot-password',
            '/api/site/reset-password',
            'client@example.com',
            'client',
            '/api/site/me',
            fn () => Client::factory()->create([
                'email' => 'client@example.com',
                'password' => Hash::make('oldpassword123'),
                'is_verified' => true,
            ])
        );
    }

    public function test_m28_seller_password_reset_flow(): void
    {
        $this->resetFlow(
            '/api/seller/forgot-password',
            '/api/seller/reset-password',
            'seller@example.com',
            'seller',
            '/api/seller/me',
            fn () => Seller::factory()->create([
                'email' => 'seller@example.com',
                'password' => Hash::make('oldpassword123'),
                'status' => 'approved',
            ])
        );
    }

    // ---- D5/V1: admin reset links point at the dashboard --------

    public function test_m28_admin_reset_link_points_at_dashboard_origin(): void
    {
        // Admin reset emails must land on the dashboard app (its
        // own reset page logs the admin in afterwards), not the
        // site — the site page used to ignore ?type and post the
        // admin token to the clients broker (400).
        config(['app.frontend_url' => 'https://mazad-world-site.vercel.app,https://dashboard-mazad-world.vercel.app']);

        Notification::fake();
        $user = User::factory()->create(['email' => 'admin@example.com']);

        $this->postJson('/api/forgot-password', ['email' => 'admin@example.com'])
            ->assertStatus(200);

        $mail = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user, &$mail) {
            $mail = $notification->toMail($user);

            return true;
        });
        $this->assertStringStartsWith('https://dashboard-mazad-world.vercel.app/mazedWorld/reset-password?token=', $mail->actionUrl);
        $this->assertStringContainsString('type=admin', $mail->actionUrl);
    }

    public function test_m28_admin_reset_link_falls_back_to_site_without_dashboard_origin(): void
    {
        // No FRONTEND_URL origin mentions "dashboard": the link
        // must fall back to the site reset page (which routes by
        // ?type since the D5 fix) instead of pointing at a
        // /mazedWorld path that does not exist on the site.
        config(['app.frontend_url' => 'https://mazad-world-site.vercel.app']);

        Notification::fake();
        $user = User::factory()->create(['email' => 'admin@example.com']);

        $this->postJson('/api/forgot-password', ['email' => 'admin@example.com'])
            ->assertStatus(200);

        $mail = null;
        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user, &$mail) {
            $mail = $notification->toMail($user);

            return true;
        });
        $this->assertStringStartsWith('https://mazad-world-site.vercel.app/reset-password?token=', $mail->actionUrl);
        $this->assertStringContainsString('type=admin', $mail->actionUrl);
    }

    // ---- M29: middleware on auction update/kill -----------------

    public function test_m29_auction_update_requires_admin_or_seller_token(): void
    {
        $auction = $this->activeAuction();

        // No token at all: 401 from the middleware.
        $this->postJson("/api/v1/auctions/update/{$auction->id}", ['title' => 'X'])
            ->assertStatus(401);

        // A client token is not an admin or seller token: 401.
        $this->asClient($this->verifiedClient());
        $this->postJson("/api/v1/auctions/update/{$auction->id}", ['title' => 'X'])
            ->assertStatus(401);

        // An admin token works.
        $this->asAdmin($this->admin());
        $this->postJson("/api/v1/auctions/update/{$auction->id}", ['title' => 'Renamed'])
            ->assertStatus(200);
        $this->assertEquals('Renamed', $auction->fresh()->title);
    }

    public function test_m29_client_management_routes_carry_middleware(): void
    {
        // Verified-OK: the admin client routes live under
        // auth:api + admin, the self-service routes under
        // auth:site (see routes/api.php). Both 401 without a token.
        $client = $this->verifiedClient();
        $this->getJson("/api/v1/clients/{$client->id}")->assertStatus(401);
        $this->getJson('/api/site/me')->assertStatus(401);

        $this->asAdmin($this->admin());
        $this->getJson("/api/v1/clients/{$client->id}")->assertStatus(200);

        $this->asClient($client);
        $this->getJson('/api/site/me')->assertStatus(200);
    }
}
