<?php

namespace Tests\Feature;

use App\Jobs\CheckPriceAlerts;
use App\Models\Auction;
use App\Models\Category;
use App\Models\Client;
use App\Notifications\PriceAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (I2): smart price alerts.
 *
 * - Create requires a category or a keyword (422 with neither)
 *   and a max_price.
 * - List / delete are scoped to the alert's own client (another
 *   client's id is 404).
 * - The hourly job notifies the alert owner when a newly created
 *   active auction matches (category, keyword, price <= max),
 *   once per auction even if the job runs twice.
 * - A non-matching auction (price above the max, wrong category,
 *   keyword not in the title/description) notifies nobody.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class PriceAlertTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function asClient(Client $client): void
    {
        Sanctum::actingAs($client, ['*'], 'site');
    }

    private function hasPriceAlertNotification(Client $client, Auction $auction): bool
    {
        return $client->notifications()
            ->where('type', PriceAlertNotification::class)
            ->get()
            ->contains(fn ($notification) => ($notification->data['auction_id'] ?? null) == $auction->id);
    }

    public function test_create_list_and_delete_price_alerts(): void
    {
        $client = $this->verifiedClient();
        $category = Category::factory()->create();

        $this->asClient($client);

        $this->postJson('/api/site/price-alerts', [
            'category_id' => $category->id,
            'max_price' => 500,
        ])
            ->assertStatus(201)
            // Test fixes: money is serialised as a decimal string
            // ('500.00'), consistent with every other price in the
            // API (Auction starting_price/current_price use the same
            // decimal:2 cast). An int 500 is never returned.
            ->assertJsonPath('data.max_price', '500.00')
            ->assertJsonPath('data.is_active', true);

        // Neither category nor keyword: 422.
        $this->postJson('/api/site/price-alerts', [
            'max_price' => 500,
        ])->assertStatus(422);

        // Keyword-only alert is fine.
        $this->postJson('/api/site/price-alerts', [
            'keyword' => 'iPhone',
            'max_price' => 1000,
        ])->assertStatus(201);

        $this->getJson('/api/site/price-alerts')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2);

        $alertId = $client->priceAlerts()->first()->id;

        $this->deleteJson("/api/site/price-alerts/{$alertId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('price_alerts', ['id' => $alertId]);
    }

    public function test_client_cannot_delete_another_clients_alert(): void
    {
        $owner = $this->verifiedClient();
        $other = $this->verifiedClient();

        $alert = $owner->priceAlerts()->create([
            'category_id' => Category::factory()->create()->id,
            'max_price' => 500,
            'is_active' => true,
        ]);

        $this->asClient($other);

        $this->deleteJson("/api/site/price-alerts/{$alert->id}")->assertStatus(404);
        $this->assertDatabaseHas('price_alerts', ['id' => $alert->id]);
    }

    public function test_matching_auction_triggers_notification_once(): void
    {
        $client = $this->verifiedClient();
        $category = Category::factory()->create();

        $client->priceAlerts()->create([
            'category_id' => $category->id,
            'keyword' => 'iPhone',
            'max_price' => 500,
            'is_active' => true,
        ]);

        $auction = Auction::factory()->create([
            'title' => 'iPhone 13 Pro',
            'description' => 'Barely used phone.',
            'category_id' => $category->id,
            'starting_price' => 400,
            'current_price' => null,
            'status' => 'active',
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ]);

        (new CheckPriceAlerts)->handle();

        $this->assertTrue($this->hasPriceAlertNotification($client, $auction));

        // Running the job again does not duplicate the notification.
        (new CheckPriceAlerts)->handle();

        $this->assertEquals(
            1,
            $client->notifications()->where('type', PriceAlertNotification::class)->count()
        );
    }

    public function test_non_matching_auction_does_not_notify(): void
    {
        $client = $this->verifiedClient();
        $category = Category::factory()->create();
        $otherCategory = Category::factory()->create();

        $client->priceAlerts()->create([
            'category_id' => $category->id,
            'keyword' => 'iPhone',
            'max_price' => 500,
            'is_active' => true,
        ]);

        // Price above the max.
        $tooExpensive = Auction::factory()->create([
            'title' => 'iPhone 13 Pro',
            'category_id' => $category->id,
            'starting_price' => 600,
            'current_price' => null,
            'status' => 'active',
        ]);

        // Wrong category.
        $wrongCategory = Auction::factory()->create([
            'title' => 'iPhone 13 Pro',
            'category_id' => $otherCategory->id,
            'starting_price' => 400,
            'current_price' => null,
            'status' => 'active',
        ]);

        // Keyword not in title/description.
        $wrongKeyword = Auction::factory()->create([
            'title' => 'Samsung Galaxy',
            'description' => 'Android phone.',
            'category_id' => $category->id,
            'starting_price' => 400,
            'current_price' => null,
            'status' => 'active',
        ]);

        // Draft auctions are not matched either.
        $draft = Auction::factory()->create([
            'title' => 'iPhone 13 Pro',
            'category_id' => $category->id,
            'starting_price' => 400,
            'current_price' => null,
            'status' => 'draft',
        ]);

        (new CheckPriceAlerts)->handle();

        foreach ([$tooExpensive, $wrongCategory, $wrongKeyword, $draft] as $auction) {
            $this->assertFalse(
                $this->hasPriceAlertNotification($client, $auction),
                "Auction {$auction->id} should not have triggered a notification."
            );
        }

        $this->assertEquals(0, $client->notifications()->count());
    }
}
