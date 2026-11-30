<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 1 (E4): watchlist endpoints.
 *
 * - POST /site/watchlist/{auctionId} adds (201), is idempotent
 *   (200 'already watched'), and 404s for a missing auction.
 * - DELETE removes (200) and 404s when the auction is not watched.
 * - GET /site/watchlist lists the client's watched auctions.
 * - AuctionResource carries 'is_watched' for site clients.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class WatchlistTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    public function test_watch_add_is_idempotent_and_lists_and_removes(): void
    {
        $client = $this->verifiedClient();
        $auction = Auction::factory()->create();

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson("/api/site/watchlist/{$auction->id}")
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.auction_id', $auction->id);

        // Watching again does not duplicate: 200 'already watched'.
        $this->postJson("/api/site/watchlist/{$auction->id}")
            ->assertStatus(200)
            ->assertJsonPath('message', 'already watched');

        $this->assertDatabaseCount('watchlists', 1);

        $this->getJson('/api/site/watchlist')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $auction->id);

        // The auction list carries the per-client watch flag.
        $this->getJson('/api/v1/auctions/show')
            ->assertStatus(200)
            ->assertJsonPath('data.0.is_watched', true);

        $this->deleteJson("/api/site/watchlist/{$auction->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseCount('watchlists', 0);

        // Removing again: 404, the auction is no longer watched.
        $this->deleteJson("/api/site/watchlist/{$auction->id}")->assertStatus(404);
    }

    public function test_watch_missing_auction_returns_404(): void
    {
        $client = $this->verifiedClient();

        Sanctum::actingAs($client, ['*'], 'site');

        $this->postJson('/api/site/watchlist/999999')->assertStatus(404);
    }

    public function test_watchlist_requires_authentication(): void
    {
        $auction = Auction::factory()->create();

        $this->getJson('/api/site/watchlist')->assertStatus(401);
        $this->postJson("/api/site/watchlist/{$auction->id}")->assertStatus(401);
        $this->deleteJson("/api/site/watchlist/{$auction->id}")->assertStatus(401);
    }

    public function test_is_watched_is_absent_for_public_requests(): void
    {
        $client = $this->verifiedClient();
        $auction = Auction::factory()->create();

        Sanctum::actingAs($client, ['*'], 'site');
        $this->postJson("/api/site/watchlist/{$auction->id}")->assertStatus(201);

        // No token: the list works, but carries no per-client flag.
        // Test fixes: the actingAs above stays cached on the 'site'
        // guard for the rest of the test, so a "public" request made
        // afterwards would still see the client (and is_watched).
        // Forgetting the guards makes this request genuinely public,
        // like a separate HTTP call in production.
        Auth::forgetGuards();
        $response = $this->getJson('/api/v1/auctions/show');
        $response->assertStatus(200);
        $this->assertArrayNotHasKey('is_watched', $response->json('data.0'));
    }
}
