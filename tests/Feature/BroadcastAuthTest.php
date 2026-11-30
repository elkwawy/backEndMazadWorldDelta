<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 1 (H7): broadcasting auth for Sanctum token clients.
 *
 * - An authenticated site client POSTing to /broadcasting/auth with
 *   channel_name private-auction.{id} and a socket_id gets 200
 *   (with the auth payload for the private channel).
 * - An admin user (api guard token) can authorise it too.
 * - An unauthenticated request gets 401.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them. In particular, verify on
 * staging that `php artisan route:list --path=broadcasting` shows
 * exactly ONE broadcasting/auth route (registered once via
 * withBroadcasting() in bootstrap/app.php).
 */
class BroadcastAuthTest extends TestCase
{
    use RefreshDatabase;

    private function authPayload(Auction $auction): array
    {
        return [
            'channel_name' => 'private-auction.'.$auction->id,
            'socket_id' => '123.456',
        ];
    }

    /**
     * Test fixes: the app's default broadcaster is 'log', whose
     * auth() returns nothing (empty 200) - it cannot sign a channel
     * authorisation. Point the test at the 'pusher' driver with fake
     * credentials instead: Pusher signs the auth payload locally
     * with HMAC (no network call), so the test proves the channel
     * authorisation itself works. Production still uses 'log' until
     * Reverb is activated (see README).
     */
    private function useSigningBroadcaster(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
        ]);

        // Test fixes: channel callbacks are registered on the driver
        // that is default when the app boots (the 'log' driver).
        // Switching the driver afterwards leaves the new pusher
        // driver with no channels, so authorisation 403s with "no
        // channel matched". Re-requiring the channels file registers
        // them on the pusher driver. (In production the driver never
        // changes at runtime, so this is test-only.)
        require base_path('routes/channels.php');
    }

    public function test_authenticated_client_can_authorize_private_auction_channel(): void
    {
        $this->useSigningBroadcaster();

        $client = Client::factory()->create(['is_verified' => true]);
        $auction = Auction::factory()->create();

        Sanctum::actingAs($client, ['*'], 'site');

        $response = $this->postJson('/broadcasting/auth', $this->authPayload($auction));

        $response->assertStatus(200);
        $response->assertJsonStructure(['auth']);
    }

    public function test_admin_user_can_authorize_private_auction_channel(): void
    {
        $this->useSigningBroadcaster();

        $admin = User::factory()->create(['role' => 'admin']);
        $auction = Auction::factory()->create();

        Sanctum::actingAs($admin, ['*'], 'api');

        $this->postJson('/broadcasting/auth', $this->authPayload($auction))->assertStatus(200);
    }

    public function test_unauthenticated_request_gets_401(): void
    {
        $auction = Auction::factory()->create();

        $this->postJson('/broadcasting/auth', $this->authPayload($auction))->assertStatus(401);
    }
}
