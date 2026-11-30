<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Client;
use App\Models\Faq;
use App\Models\FraudFlag;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Dashboard QA (backend half): C2, H6, H12, M14, M15, M17/B30,
 * B22, B31 - plus B17 (auction_id filter on the admin bids list).
 *
 * Every test below covers a behaviour the QA report asked the
 * backend to add or change; nothing here changes a route, a
 * response field, or a migration.
 */
class DashboardQaBackendTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['role' => 'admin'], $overrides));
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin']);
    }

    private function asAdmin(?User $user = null): void
    {
        Sanctum::actingAs($user ?? $this->admin(), ['*'], 'api');
    }

    private function asSuperAdmin(): void
    {
        Sanctum::actingAs($this->superAdmin(), ['*'], 'api');
    }

    private function bid(Auction $auction, Client $client, float $value): Bid
    {
        return Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            'bid_value' => $value,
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

    private function auctionWithImages(array $paths, array $overrides = []): Auction
    {
        Storage::fake('public');

        foreach ($paths as $path) {
            Storage::disk('public')->put($path, 'fake-image-content');
        }

        return Auction::factory()->create(array_merge(['images' => $paths], $overrides));
    }

    // ---- C2: throttle isolation -----------------------------------

    public function test_c2_five_failed_admin_logins_do_not_lock_forgot_password(): void
    {
        Mail::fake();
        $admin = $this->admin(['email' => 'admin@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'admin@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        // Same IP, same minute - must still work (own bucket).
        $this->postJson('/api/forgot-password', [
            'email' => 'admin@example.com',
        ])->assertStatus(200);

        // And the 6th login attempt on its OWN bucket still 429s.
        $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_c2_five_failed_site_logins_do_not_lock_site_forgot_password(): void
    {
        Mail::fake();
        Client::factory()->create(['email' => 'client@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/site/login', [
                'email' => 'client@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/site/forgot-password', [
            'email' => 'client@example.com',
        ])->assertStatus(200);

        $this->postJson('/api/site/login', [
            'email' => 'client@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_c2_five_failed_seller_logins_do_not_lock_seller_forgot_password(): void
    {
        Mail::fake();
        Seller::factory()->approved()->create(['email' => 'seller@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/seller/login', [
                'email' => 'seller@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/seller/forgot-password', [
            'email' => 'seller@example.com',
        ])->assertStatus(200);

        $this->postJson('/api/seller/login', [
            'email' => 'seller@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }

    public function test_c2_admin_login_and_site_login_have_separate_buckets(): void
    {
        $this->admin(['email' => 'admin@example.com']);
        Client::factory()->create(['email' => 'client@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'admin@example.com',
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        // Site login on the same IP is untouched by the admin bucket.
        $this->postJson('/api/site/login', [
            'email' => 'client@example.com',
            'password' => 'password',
        ])->assertStatus(200);
    }

    // ---- H6 + B17: bid status + auction_id filter -----------------

    public function test_h6_admin_bid_list_computes_status(): void
    {
        $this->asAdmin();
        $winner = Client::factory()->create();
        $loser = Client::factory()->create();

        $active = Auction::factory()->create([
            'status' => 'active', 'current_price' => 150,
            'start_time' => now()->subHour(), 'end_time' => now()->addDay(),
        ]);
        $leading = $this->bid($active, $winner, 150);
        $outbid = $this->bid($active, $loser, 100);

        $completed = Auction::factory()->create([
            'status' => 'completed', 'current_price' => 500,
            'winner_id' => $winner->id,
            'start_time' => now()->subDays(2), 'end_time' => now()->subDay(),
        ]);
        $won = $this->bid($completed, $winner, 500);
        $lost = $this->bid($completed, $loser, 400);

        $awaiting = Auction::factory()->create([
            'status' => 'awaiting_payment', 'current_price' => 300,
            'winner_id' => $winner->id,
            'start_time' => now()->subDays(2), 'end_time' => now()->subDay(),
        ]);
        $awaitingBid = $this->bid($awaiting, $winner, 300);

        $response = $this->getJson('/api/v1/bids?per_page=15')->assertStatus(200);
        $byId = collect($response->json('data'))->keyBy('id');

        $this->assertEquals('leading', $byId[$leading->id]['status']);
        $this->assertEquals('outbid', $byId[$outbid->id]['status']);
        $this->assertEquals('won', $byId[$won->id]['status']);
        $this->assertEquals('lost', $byId[$lost->id]['status']);
        $this->assertEquals('awaiting_payment', $byId[$awaitingBid->id]['status']);
        $this->assertEquals($active->id, $byId[$leading->id]['auction']['id']);
    }

    public function test_b17_admin_bid_list_filters_by_auction_id(): void
    {
        $this->asAdmin();
        $client = Client::factory()->create();
        $first = Auction::factory()->create();
        $second = Auction::factory()->create();
        $this->bid($first, $client, 120);
        $this->bid($second, $client, 130);

        $response = $this->getJson("/api/v1/bids?auction_id={$first->id}")
            ->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals($first->id, $response->json('data.0.auction_id'));

        $this->getJson('/api/v1/bids?auction_id=999999')->assertStatus(422);
        $this->getJson('/api/v1/bids?auction_id=bogus')->assertStatus(422);
    }

    // ---- H12: current_price prohibited on create ------------------

    public function test_h12_create_auction_with_current_price_is_rejected(): void
    {
        Storage::fake('public');
        $this->asAdmin();
        $category = Category::factory()->create();

        $payload = [
            'title' => 'No phantom price',
            'description' => 'Desc',
            'paymentLink' => 'https://example.com/pay',
            'images' => [UploadedFile::fake()->image('a.jpg')],
            'starting_price' => 100,
            'current_price' => 999,
            'category_id' => $category->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDay()->toDateTimeString(),
        ];

        $this->postJson('/api/v1/auctions/create', $payload)
            ->assertStatus(422)
            ->assertJsonPath('data.errors.current_price.0', 'The current price field is prohibited.');

        // Without it, creation works and current_price stays NULL.
        unset($payload['current_price']);

        $this->postJson('/api/v1/auctions/create', $payload)
            ->assertStatus(201)
            ->assertJsonPath('data.current_price', null);
    }

    public function test_h12_seller_create_with_current_price_is_rejected(): void
    {
        Storage::fake('public');
        $seller = Seller::factory()->approved()->create();
        Sanctum::actingAs($seller, ['*'], 'seller');
        $category = Category::factory()->create();

        $this->postJson('/api/seller/auctions', [
            'title' => 'Seller phantom price',
            'description' => 'Desc',
            'paymentLink' => 'https://example.com/pay',
            'images' => [UploadedFile::fake()->image('a.jpg')],
            'starting_price' => 100,
            'current_price' => 999,
            'category_id' => $category->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDay()->toDateTimeString(),
        ])->assertStatus(422);
    }

    // ---- M14: reviewer name on fraud flags ------------------------

    public function test_m14_fraud_flag_list_exposes_reviewer_name(): void
    {
        $reviewer = $this->admin(['name' => 'Reviewer Admin']);
        $this->asAdmin($reviewer);

        $reviewed = FraudFlag::create([
            'client_id' => Client::factory()->create()->id,
            'rule' => 'bid_velocity',
            'details' => ['threshold' => 10],
            'status' => 'reviewed',
            'reviewed_by' => $reviewer->id,
            'admin_note' => 'Checked.',
        ]);
        $open = FraudFlag::create([
            'client_id' => Client::factory()->create()->id,
            'rule' => 'bid_velocity',
            'details' => ['threshold' => 10],
            'status' => 'open',
        ]);

        $response = $this->getJson('/api/v1/fraud-flags?per_page=15')->assertStatus(200);
        $byId = collect($response->json('data'))->keyBy('id');

        $this->assertEquals($reviewer->id, $byId[$reviewed->id]['reviewed_by']);
        $this->assertEquals('Reviewer Admin', $byId[$reviewed->id]['reviewed_by_name']);
        $this->assertNull($byId[$open->id]['reviewed_by']);
        $this->assertNull($byId[$open->id]['reviewed_by_name']);
    }

    public function test_m14_review_response_includes_reviewer_name(): void
    {
        $reviewer = $this->admin(['name' => 'Reviewer Admin']);
        $this->asAdmin($reviewer);

        $flag = FraudFlag::create([
            'client_id' => Client::factory()->create()->id,
            'rule' => 'bid_velocity',
            'details' => ['threshold' => 10],
            'status' => 'open',
        ]);

        $this->postJson("/api/v1/fraud-flags/{$flag->id}/review", ['admin_note' => 'OK'])
            ->assertStatus(200)
            ->assertJsonPath('data.reviewed_by', $reviewer->id)
            ->assertJsonPath('data.reviewed_by_name', 'Reviewer Admin');
    }

    // ---- M15: orders search ---------------------------------------

    public function test_m15_orders_search_by_client_auction_and_reference(): void
    {
        $this->asAdmin();
        $zahra = Client::factory()->create(['name' => 'Zahra Search', 'email' => 'zahra@example.com']);
        $other = Client::factory()->create(['name' => 'Other Person', 'email' => 'other@example.com']);
        $gadget = Auction::factory()->create(['title' => 'Unique Gadget Auction']);
        $plain = Auction::factory()->create(['title' => 'Plain Item']);

        Order::create([
            'auction_id' => $gadget->id, 'client_id' => $zahra->id,
            'amount' => 200, 'status' => 'pending_payment',
            'payment_deadline' => now()->addDay(), 'payment_reference' => 'PAY-XYZ-123',
        ]);
        Order::create([
            'auction_id' => $plain->id, 'client_id' => $other->id,
            'amount' => 100, 'status' => 'paid',
            'payment_deadline' => now()->addDay(), 'payment_reference' => 'PAY-OTHER-1',
        ]);

        $byClient = $this->getJson('/api/v1/orders?q=Zahra')->assertStatus(200);
        $this->assertCount(1, $byClient->json('data'));
        $this->assertEquals('PAY-XYZ-123', $byClient->json('data.0.payment_reference'));

        $byEmail = $this->getJson('/api/v1/orders?q=zahra@example.com')->assertStatus(200);
        $this->assertCount(1, $byEmail->json('data'));

        $byAuction = $this->getJson('/api/v1/orders?q=Gadget')->assertStatus(200);
        $this->assertCount(1, $byAuction->json('data'));

        $byReference = $this->getJson('/api/v1/orders?q=PAY-XYZ-123')->assertStatus(200);
        $this->assertCount(1, $byReference->json('data'));

        $none = $this->getJson('/api/v1/orders?q=does-not-match-anything')->assertStatus(200);
        $this->assertCount(0, $none->json('data'));

        // Search composes with the status filter.
        $filtered = $this->getJson('/api/v1/orders?q=Zahra&status=paid')->assertStatus(200);
        $this->assertCount(0, $filtered->json('data'));
    }

    // ---- M17 / B30: seller filter on admin auctions ---------------

    public function test_m17_admin_auction_list_filters_by_seller_id(): void
    {
        $this->asAdmin();
        $first = Seller::factory()->approved()->create();
        $second = Seller::factory()->approved()->create();
        Auction::factory()->create(['seller_id' => $first->id, 'title' => 'First seller auction']);
        Auction::factory()->create(['seller_id' => $second->id, 'title' => 'Second seller auction']);
        Auction::factory()->create(['seller_id' => null, 'title' => 'Admin auction']);

        $response = $this->getJson("/api/v1/auctions?seller_id={$first->id}&per_page=15")
            ->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertEquals('First seller auction', $response->json('data.0.title'));

        $this->getJson('/api/v1/auctions?seller_id=999999')->assertStatus(422);
    }

    public function test_m17_seller_filter_does_not_leak_into_public_list(): void
    {
        $seller = Seller::factory()->approved()->create();
        Auction::factory()->create(['seller_id' => $seller->id, 'status' => 'active', 'title' => 'Seller auction']);
        Auction::factory()->create(['seller_id' => null, 'status' => 'active', 'title' => 'Admin auction']);

        // The public list ignores seller_id entirely (no 422, no
        // filtering): both active auctions are returned.
        $response = $this->getJson("/api/v1/auctions/show?seller_id={$seller->id}&per_page=15")
            ->assertStatus(200);
        $titles = collect($response->json('data'))->pluck('title')->all();
        $this->assertContains('Seller auction', $titles);
        $this->assertContains('Admin auction', $titles);
    }

    // ---- B22: auction image management ----------------------------

    public function test_b22_update_without_image_fields_keeps_all_images(): void
    {
        $this->asAdmin();
        $auction = $this->auctionWithImages(['auctions/old1.jpg', 'auctions/old2.jpg']);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", ['title' => 'Renamed'])
            ->assertStatus(200);

        $this->assertEquals(
            ['auctions/old1.jpg', 'auctions/old2.jpg'],
            $auction->fresh()->storedImagePaths()
        );
        Storage::disk('public')->assertExists('auctions/old1.jpg');
        Storage::disk('public')->assertExists('auctions/old2.jpg');
    }

    public function test_b22_existing_images_only_keeps_exactly_those(): void
    {
        $this->asAdmin();
        $auction = $this->auctionWithImages(['auctions/old1.jpg', 'auctions/old2.jpg']);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'existing_images' => ['auctions/old1.jpg'],
        ])->assertStatus(200);

        $this->assertEquals(['auctions/old1.jpg'], $auction->fresh()->storedImagePaths());
        Storage::disk('public')->assertExists('auctions/old1.jpg');
        Storage::disk('public')->assertMissing('auctions/old2.jpg');
    }

    public function test_b22_existing_images_accepts_full_urls_and_ignores_unknown(): void
    {
        $this->asAdmin();
        $auction = $this->auctionWithImages(['auctions/old1.jpg', 'auctions/old2.jpg']);
        $url = Storage::disk('public')->url('auctions/old2.jpg');

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'existing_images' => [$url, 'auctions/does-not-exist.jpg', '/storage/auctions/old1.jpg'],
        ])->assertStatus(200);

        $this->assertEquals(
            ['auctions/old1.jpg', 'auctions/old2.jpg'],
            $auction->fresh()->storedImagePaths()
        );
        Storage::disk('public')->assertExists('auctions/old1.jpg');
        Storage::disk('public')->assertExists('auctions/old2.jpg');
    }

    public function test_b22_new_images_only_replace_all(): void
    {
        $this->asAdmin();
        $auction = $this->auctionWithImages(['auctions/old1.jpg', 'auctions/old2.jpg']);

        $response = $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'images' => [UploadedFile::fake()->image('brand-new.jpg')],
        ])->assertStatus(200);

        $paths = $auction->fresh()->storedImagePaths();
        $this->assertCount(1, $paths);
        $this->assertStringStartsWith('auctions/', $paths[0]);
        Storage::disk('public')->assertExists($paths[0]);
        Storage::disk('public')->assertMissing('auctions/old1.jpg');
        Storage::disk('public')->assertMissing('auctions/old2.jpg');
        $this->assertCount(1, $response->json('data.images'));
    }

    public function test_b22_existing_plus_new_images_keep_and_add(): void
    {
        $this->asAdmin();
        $auction = $this->auctionWithImages(['auctions/old1.jpg', 'auctions/old2.jpg']);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'existing_images' => ['auctions/old2.jpg'],
            'images' => [UploadedFile::fake()->image('added.jpg')],
        ])->assertStatus(200);

        $paths = $auction->fresh()->storedImagePaths();
        $this->assertCount(2, $paths);
        $this->assertContains('auctions/old2.jpg', $paths);
        Storage::disk('public')->assertExists('auctions/old2.jpg');
        Storage::disk('public')->assertMissing('auctions/old1.jpg');
        Storage::disk('public')->assertExists($paths[1]);
    }

    public function test_b22_seller_draft_gets_same_image_behaviour(): void
    {
        $seller = Seller::factory()->approved()->create();
        Sanctum::actingAs($seller, ['*'], 'seller');
        $auction = $this->auctionWithImages(
            ['auctions/old1.jpg', 'auctions/old2.jpg'],
            ['seller_id' => $seller->id, 'status' => 'draft']
        );

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'existing_images' => ['auctions/old1.jpg'],
            'images' => [UploadedFile::fake()->image('added.jpg')],
        ])->assertStatus(200);

        $paths = $auction->fresh()->storedImagePaths();
        $this->assertCount(2, $paths);
        $this->assertContains('auctions/old1.jpg', $paths);
        Storage::disk('public')->assertMissing('auctions/old2.jpg');
    }

    // ---- B31: fraud-thresholds settings endpoint ------------------

    public function test_b31_super_admin_can_update_fraud_thresholds_partially(): void
    {
        $this->asSuperAdmin();

        $this->putJson('/api/v1/settings/fraud-thresholds', [
            'fraud_velocity_threshold' => 3,
        ])->assertStatus(200)
            ->assertJsonPath('data.fraud_velocity_threshold', '3')
            ->assertJsonPath('data.fraud_velocity_window_minutes', '5')
            ->assertJsonPath('data.fraud_new_account_age_hours', '24')
            ->assertJsonPath('data.fraud_new_account_amount', '5000');

        $this->assertEquals('3', PlatformSetting::get('fraud_velocity_threshold'));
        $this->assertEquals('5', PlatformSetting::get('fraud_velocity_window_minutes'));
    }

    public function test_b31_super_admin_can_update_all_fraud_thresholds(): void
    {
        $this->asSuperAdmin();

        $this->putJson('/api/v1/settings/fraud-thresholds', [
            'fraud_velocity_threshold' => 20,
            'fraud_velocity_window_minutes' => 10,
            'fraud_new_account_age_hours' => 48,
            'fraud_new_account_amount' => 10000,
        ])->assertStatus(200)
            ->assertJsonPath('data.fraud_velocity_threshold', '20')
            ->assertJsonPath('data.fraud_velocity_window_minutes', '10')
            ->assertJsonPath('data.fraud_new_account_age_hours', '48')
            ->assertJsonPath('data.fraud_new_account_amount', '10000');
    }

    public function test_b31_fraud_thresholds_reject_non_positive_values(): void
    {
        $this->asSuperAdmin();

        foreach ([
            ['fraud_velocity_threshold' => 0],
            ['fraud_velocity_threshold' => -1],
            ['fraud_velocity_window_minutes' => 'abc'],
            ['fraud_new_account_amount' => 1.5],
        ] as $payload) {
            $this->putJson('/api/v1/settings/fraud-thresholds', $payload)
                ->assertStatus(422);
        }

        // Nothing changed by the rejected requests.
        $this->assertEquals('10', PlatformSetting::get('fraud_velocity_threshold'));
    }

    public function test_b31_fraud_thresholds_require_super_admin(): void
    {
        $this->putJson('/api/v1/settings/fraud-thresholds', [
            'fraud_velocity_threshold' => 3,
        ])->assertStatus(401);

        $this->asAdmin();
        $this->putJson('/api/v1/settings/fraud-thresholds', [
            'fraud_velocity_threshold' => 3,
        ])->assertStatus(403);

        $this->assertEquals('10', PlatformSetting::get('fraud_velocity_threshold'));
    }

    public function test_b31_settings_index_returns_fraud_thresholds(): void
    {
        $this->asSuperAdmin();

        $this->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.fraud_velocity_threshold', '10')
            ->assertJsonPath('data.fraud_velocity_window_minutes', '5')
            ->assertJsonPath('data.fraud_new_account_age_hours', '24')
            ->assertJsonPath('data.fraud_new_account_amount', '5000');
    }

    public function test_h7_faq_index_filters_by_is_active(): void
    {
        Faq::create(['question' => 'Active Q?', 'answer' => 'A.', 'is_active' => true]);
        $inactive = Faq::create(['question' => 'Inactive Q?', 'answer' => 'H.', 'is_active' => false]);

        // Default (no param): public behaviour unchanged — active only.
        $this->getJson('/api/v1/faqs')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissing(['question' => 'Inactive Q?']);

        // Admin dashboard filter: inactive only.
        $this->getJson('/api/v1/faqs?is_active=0')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $inactive->id);

        // Active only, explicit.
        $this->getJson('/api/v1/faqs?is_active=1')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonMissing(['question' => 'Inactive Q?']);

        // Re-activating via the existing update endpoint brings it back.
        $this->asAdmin();
        $this->postJson("/api/v1/faqs/update/{$inactive->id}", ['is_active' => true])
            ->assertStatus(200);

        $this->getJson('/api/v1/faqs')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2);
    }
}
