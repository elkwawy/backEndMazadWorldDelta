<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (H5): seller accounts.
 *
 * - Register creates a 'pending' seller (no token, no rights).
 * - A pending seller MAY log in (200 + token) but cannot create
 *   auctions (403) until an admin approves them.
 * - Rejected / suspended sellers cannot log in (403).
 * - An approved seller creates auctions, always as 'draft'.
 * - An admin approves a draft seller auction -> 'active' when its
 *   start_time passed, 'scheduled' when it is still in the future.
 * - A seller cannot update or delete another seller's auction
 *   (403) or an admin auction (403).
 * - Admins list / show / approve / reject / suspend sellers.
 * - A seller sees only orders of their own auctions.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class SellerTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function asAdmin(): void
    {
        Sanctum::actingAs($this->admin(), ['*'], 'api');
    }

    private function asSeller(Seller $seller): void
    {
        Sanctum::actingAs($seller, ['*'], 'seller');
    }

    private function draftSellerAuction(Seller $seller, array $overrides = []): Auction
    {
        return Auction::factory()->create(array_merge([
            'seller_id' => $seller->id,
            'status' => 'draft',
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ], $overrides));
    }

    public function test_register_creates_pending_seller(): void
    {
        $this->postJson('/api/seller/register', [
            'name' => 'Seller One',
            'email' => 'seller@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'business_name' => 'Seller Shop',
        ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.email', 'seller@example.com')
            ->assertJsonMissingPath('data.password');

        $this->assertDatabaseHas('sellers', [
            'email' => 'seller@example.com',
            'status' => 'pending',
        ]);
    }

    public function test_register_requires_password_of_at_least_8(): void
    {
        $this->postJson('/api/seller/register', [
            'name' => 'Seller One',
            'email' => 'seller@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422);
    }

    public function test_pending_seller_may_login_but_cannot_create_auctions(): void
    {
        $seller = Seller::factory()->create(['status' => 'pending']);

        $this->postJson('/api/seller/login', [
            'email' => $seller->email,
            'password' => 'password',
        ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.status', 'pending');

        $this->asSeller($seller);

        Storage::fake('public');

        $this->post('/api/seller/auctions', [
            'title' => 'Pending seller auction',
            'description' => 'Should be refused.',
            'paymentLink' => 'https://example.com/pay',
            'images' => [UploadedFile::fake()->image('auction.jpg')],
            'starting_price' => 100,
            'category_id' => Category::factory()->create()->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDays(2)->toDateTimeString(),
        ])->assertStatus(403);

        $this->assertDatabaseCount('auctions', 0);
    }

    public function test_rejected_and_suspended_sellers_cannot_login(): void
    {
        $rejected = Seller::factory()->create(['status' => 'rejected']);
        $suspended = Seller::factory()->create(['status' => 'suspended']);

        $this->postJson('/api/seller/login', [
            'email' => $rejected->email,
            'password' => 'password',
        ])->assertStatus(403);

        $this->postJson('/api/seller/login', [
            'email' => $suspended->email,
            'password' => 'password',
        ])->assertStatus(403);
    }

    public function test_wrong_password_is_unified_401(): void
    {
        $seller = Seller::factory()->create(['status' => 'approved']);

        $this->postJson('/api/seller/login', [
            'email' => $seller->email,
            'password' => 'wrong-password',
        ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid credentials');
    }

    public function test_approved_seller_creates_auction_as_draft(): void
    {
        $seller = Seller::factory()->approved()->create();
        $category = Category::factory()->create();

        $this->asSeller($seller);

        Storage::fake('public');

        $this->post('/api/seller/auctions', [
            'title' => 'Seller auction',
            'description' => 'A draft until approved.',
            'paymentLink' => 'https://example.com/pay',
            'images' => [UploadedFile::fake()->image('auction.jpg')],
            'starting_price' => 100,
            'category_id' => $category->id,
            'start_time' => now()->addHour()->toDateTimeString(),
            'end_time' => now()->addDays(2)->toDateTimeString(),
            // A seller trying to force the status is ignored.
            'status' => 'active',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.seller_id', $seller->id);
    }

    public function test_admin_approves_draft_seller_auction_to_active_or_scheduled(): void
    {
        $seller = Seller::factory()->approved()->create();
        $pastStart = $this->draftSellerAuction($seller);
        $futureStart = $this->draftSellerAuction($seller, [
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
        ]);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/{$pastStart->id}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'active');

        $this->postJson("/api/v1/auctions/{$futureStart->id}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'scheduled');
    }

    public function test_admin_cannot_approve_admin_auction_or_active_seller_auction(): void
    {
        $seller = Seller::factory()->approved()->create();
        $adminAuction = Auction::factory()->create(['status' => 'draft', 'seller_id' => null]);
        $activeSellerAuction = Auction::factory()->create(['status' => 'active', 'seller_id' => $seller->id]);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/{$adminAuction->id}/approve")->assertStatus(409);
        $this->postJson("/api/v1/auctions/{$activeSellerAuction->id}/approve")->assertStatus(409);
    }

    public function test_seller_cannot_touch_another_sellers_auction(): void
    {
        $owner = Seller::factory()->approved()->create();
        $other = Seller::factory()->approved()->create();
        $auction = $this->draftSellerAuction($owner);
        $adminAuction = Auction::factory()->create(['status' => 'active', 'seller_id' => null]);

        $this->asSeller($other);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", ['title' => 'Hijacked'])
            ->assertStatus(403);

        $this->deleteJson("/api/v1/auctions/delete/{$auction->id}")
            ->assertStatus(403);

        // An admin auction is not theirs either.
        $this->postJson("/api/v1/auctions/update/{$adminAuction->id}", ['title' => 'Hijacked'])
            ->assertStatus(403);

        $this->assertDatabaseHas('auctions', ['id' => $auction->id]);
    }

    public function test_seller_can_update_their_own_auction_but_not_its_status(): void
    {
        $seller = Seller::factory()->approved()->create();
        $auction = $this->draftSellerAuction($seller);

        $this->asSeller($seller);

        $this->postJson("/api/v1/auctions/update/{$auction->id}", [
            'title' => 'New title',
            'status' => 'active',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'New title')
            ->assertJsonPath('data.status', 'draft');
    }

    public function test_admin_manages_sellers_and_filters_by_status(): void
    {
        $pending = Seller::factory()->create(['status' => 'pending']);
        Seller::factory()->approved()->create();

        $this->asAdmin();

        $this->getJson('/api/v1/sellers?status=pending')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $pending->id);

        $this->getJson('/api/v1/sellers?status=bogus')->assertStatus(422);

        $this->postJson("/api/v1/sellers/{$pending->id}/approve")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'approved');

        // Approval stamps verified_at (checked in the DB, not by
        // exact timestamp string - the two clocks differ).
        $this->assertNotNull($pending->fresh()->verified_at);

        $this->postJson("/api/v1/sellers/{$pending->id}/suspend")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'suspended');

        $this->postJson("/api/v1/sellers/{$pending->id}/reject")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'rejected');

        // Sellers are admin-only: a client token gets 401 here.
        // Test fixes: forget the guards first - see FraudDetectionTest
        // for why (the admin from asAdmin() stays cached on the 'api'
        // guard across actingAs calls inside one test).
        $client = Client::factory()->create(['is_verified' => true]);
        Auth::forgetGuards();
        Sanctum::actingAs($client, ['*'], 'site');
        $this->getJson('/api/v1/sellers')->assertStatus(401);
    }

    public function test_seller_sees_only_orders_of_their_own_auctions(): void
    {
        $seller = Seller::factory()->approved()->create();
        $otherSeller = Seller::factory()->approved()->create();
        $client = Client::factory()->create(['is_verified' => true]);

        $ownAuction = Auction::factory()->create(['seller_id' => $seller->id, 'status' => 'awaiting_payment']);
        $otherAuction = Auction::factory()->create(['seller_id' => $otherSeller->id, 'status' => 'awaiting_payment']);

        Order::create([
            'auction_id' => $ownAuction->id,
            'client_id' => $client->id,
            'amount' => 200,
            'commission_total' => 10,
            'commission_buyer' => 5,
            'commission_seller' => 5,
            'status' => 'pending_payment',
            'payment_deadline' => now()->addDay(),
        ]);

        Order::create([
            'auction_id' => $otherAuction->id,
            'client_id' => $client->id,
            'amount' => 300,
            'commission_total' => 15,
            'commission_buyer' => 7.5,
            'commission_seller' => 7.5,
            'status' => 'pending_payment',
            'payment_deadline' => now()->addDay(),
        ]);

        $this->asSeller($seller);

        $this->getJson('/api/seller/orders')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.auction_id', $ownAuction->id);

        $this->getJson('/api/seller/auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
    }
}
