<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 2-A (H4): commission settings.
 *
 * - Defaults seeded by migration 000014: 5 total, 2.5 buyer,
 *   2.5 seller.
 * - A super admin can update the split; a split that does not add up
 *   to the total is rejected with 422.
 * - Order commission math: a 10000 winning amount produces
 *   total 500 / buyer 250 / seller 250 at the defaults.
 * - Settings endpoints are super-admin-only (401 without a token,
 *   403 for a non-admin user AND for a staff admin - Wave Final).
 *
 * NOTE: these tests were written in Wave 2-A but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class CommissionSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        // Wave Final (super admin): settings are owner-only, so
        // the "admin" in these tests is a super_admin.
        return User::factory()->create(['role' => 'super_admin']);
    }

    public function test_defaults_are_seeded(): void
    {
        $this->assertEquals('5', PlatformSetting::get('commission_total_percent'));
        $this->assertEquals('2.5', PlatformSetting::get('commission_buyer_percent'));
        $this->assertEquals('2.5', PlatformSetting::get('commission_seller_percent'));

        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.commission_total_percent', '5')
            ->assertJsonPath('data.commission_buyer_percent', '2.5')
            ->assertJsonPath('data.commission_seller_percent', '2.5')
            ->assertJsonPath('data.auto_bid_tiers.0.step', 10)
            ->assertJsonPath('data.auto_bid_tiers.2.max', null);
    }

    public function test_admin_can_update_commission(): void
    {
        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->putJson('/api/v1/settings/commission', [
            'commission_total_percent' => 10,
            'commission_buyer_percent' => 6,
            'commission_seller_percent' => 4,
        ])->assertStatus(200)
            ->assertJsonPath('data.commission_total_percent', '10')
            ->assertJsonPath('data.commission_buyer_percent', '6')
            ->assertJsonPath('data.commission_seller_percent', '4');

        $this->assertEquals('10', PlatformSetting::get('commission_total_percent'));
    }

    public function test_mismatched_split_is_rejected(): void
    {
        Sanctum::actingAs($this->admin(), ['*'], 'api');

        // 6 + 3 = 9, not 10.
        $this->putJson('/api/v1/settings/commission', [
            'commission_total_percent' => 10,
            'commission_buyer_percent' => 6,
            'commission_seller_percent' => 3,
        ])->assertStatus(422);

        // Defaults untouched.
        $this->assertEquals('5', PlatformSetting::get('commission_total_percent'));
    }

    public function test_settings_endpoints_require_admin(): void
    {
        $this->getJson('/api/v1/settings')->assertStatus(401);

        $member = User::factory()->create(['role' => 'member']);
        Sanctum::actingAs($member, ['*'], 'api');

        $this->getJson('/api/v1/settings')->assertStatus(403);
        $this->putJson('/api/v1/settings/commission', [
            'commission_total_percent' => 10,
            'commission_buyer_percent' => 5,
            'commission_seller_percent' => 5,
        ])->assertStatus(403);

        // Wave Final (super admin): a STAFF admin is also refused
        // - settings are owner-only now.
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*'], 'api');

        $this->getJson('/api/v1/settings')->assertStatus(403);
    }

    public function test_order_commission_math_on_10000_winning_amount(): void
    {
        $winner = Client::factory()->create(['is_verified' => true]);
        $auction = Auction::factory()->create([
            'starting_price' => 100,
            'current_price' => 10000,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinute(),
            'status' => 'active',
        ]);

        Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $winner->id,
            'bid_value' => 10000,
            'name' => $winner->name,
            'email' => $winner->email,
            'phone' => null,
            'payment_method' => null,
            'product_title' => $auction->title,
            'product_image_url' => null,
            'product_price' => $auction->starting_price,
            'is_read' => false,
        ]);

        (new CloseExpiredAuctions)->handle();

        $order = Order::first();
        $this->assertNotNull($order);
        $this->assertEquals(10000.0, (float) $order->amount);
        $this->assertEquals(500.0, (float) $order->commission_total);
        $this->assertEquals(250.0, (float) $order->commission_buyer);
        $this->assertEquals(250.0, (float) $order->commission_seller);
    }

    public function test_admin_can_update_auto_bid_tiers_and_bad_tiers_rejected(): void
    {
        Sanctum::actingAs($this->admin(), ['*'], 'api');

        $this->putJson('/api/v1/settings/auto-bid-tiers', [
            'tiers' => [
                ['max' => 499.99, 'step' => 5],
                ['max' => null, 'step' => 25],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.auto_bid_tiers.0.step', 5)
            ->assertJsonPath('data.auto_bid_tiers.1.max', null);

        // Last tier must be unbounded (max null).
        $this->putJson('/api/v1/settings/auto-bid-tiers', [
            'tiers' => [
                ['max' => 499.99, 'step' => 5],
                ['max' => 9999.99, 'step' => 25],
            ],
        ])->assertStatus(422);

        // Tiers must be ascending by max.
        $this->putJson('/api/v1/settings/auto-bid-tiers', [
            'tiers' => [
                ['max' => 9999.99, 'step' => 50],
                ['max' => 499.99, 'step' => 5],
                ['max' => null, 'step' => 25],
            ],
        ])->assertStatus(422);
    }
}
