<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (H6): admin analytics overview.
 *
 * - An admin gets the full overview shape with correct counts,
 *   revenue, average final price and payment completion rate.
 * - A non-admin user gets 403, no token gets 401.
 * - Refresh forgets the cache (the next overview recomputes).
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*'], 'api');
    }

    public function test_admin_gets_overview_shape_and_numbers(): void
    {
        $client = Client::factory()->create(['is_verified' => true]);
        Client::factory()->create(['is_verified' => false]);

        $active = Auction::factory()->create(['status' => 'active']);
        Auction::factory()->create(['status' => 'ended', 'winner_id' => null]);
        Auction::factory()->create(['status' => 'completed', 'current_price' => 500]);
        Auction::factory()->create(['status' => 'draft']);

        Bid::create([
            'auction_id' => $active->id,
            'client_id' => $client->id,
            'bid_value' => 150,
            'name' => $client->name,
            'email' => $client->email,
            'product_title' => $active->title,
        ]);

        Order::create([
            'auction_id' => $active->id,
            'client_id' => $client->id,
            'amount' => 1000,
            'commission_total' => 50,
            'commission_buyer' => 25,
            'commission_seller' => 25,
            'status' => 'paid',
            'payment_deadline' => now()->addDay(),
            'paid_at' => now(),
        ]);

        Order::create([
            'auction_id' => $active->id,
            'client_id' => $client->id,
            'amount' => 800,
            'commission_total' => 40,
            'commission_buyer' => 20,
            'commission_seller' => 20,
            'status' => 'expired',
            'payment_deadline' => now()->subHour(),
        ]);

        Seller::factory()->create(['status' => 'pending']);
        Seller::factory()->approved()->create();

        $this->asAdmin();

        $this->getJson('/api/v1/analytics/overview')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.auctions.active', 1)
            ->assertJsonPath('data.auctions.ended', 1)
            ->assertJsonPath('data.auctions.completed', 1)
            ->assertJsonPath('data.auctions.draft', 1)
            ->assertJsonPath('data.auctions.without_winner', 1)
            ->assertJsonPath('data.bids_today', 1)
            ->assertJsonPath('data.orders.paid', 1)
            ->assertJsonPath('data.orders.expired', 1)
            ->assertJsonPath('data.orders.pending_payment', 0)
            ->assertJsonPath('data.clients.total', 2)
            ->assertJsonPath('data.clients.verified', 1)
            ->assertJsonPath('data.clients.new_today', 2)
            ->assertJsonPath('data.sellers.pending', 1)
            ->assertJsonPath('data.sellers.approved', 1)
            ->assertJsonPath('data.revenue.paid_orders_total', 1000)
            ->assertJsonPath('data.revenue.commission_total', 50)
            ->assertJsonPath('data.avg_final_price_completed', 500)
            ->assertJsonPath('data.payment_completion_rate', 50);
    }

    public function test_analytics_requires_admin(): void
    {
        $this->getJson('/api/v1/analytics/overview')->assertStatus(401);

        Sanctum::actingAs(User::factory()->create(['role' => 'member']), ['*'], 'api');
        $this->getJson('/api/v1/analytics/overview')->assertStatus(403);
        $this->postJson('/api/v1/analytics/refresh')->assertStatus(403);
    }

    public function test_refresh_clears_the_cached_overview(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/analytics/overview')->assertStatus(200);

        // A new auction created after the first call must show up
        // after a refresh (the cached payload would hide it).
        Auction::factory()->create(['status' => 'active']);

        $this->postJson('/api/v1/analytics/refresh')
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->getJson('/api/v1/analytics/overview')
            ->assertStatus(200)
            ->assertJsonPath('data.auctions.active', 1);
    }
}
