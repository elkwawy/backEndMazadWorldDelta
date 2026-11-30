<?php

namespace Tests\Feature;

use App\Jobs\CloseExpiredAuctions;
use App\Jobs\NotifyEndingSoonAuctions;
use App\Models\Auction;
use App\Models\Client;
use App\Models\Watchlist;
use App\Notifications\AuctionEndingSoonNotification;
use App\Notifications\AuctionLostNotification;
use App\Notifications\AuctionWonNotification;
use App\Notifications\OutbidNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 1 (E1): notifications.
 *
 * - A previous highest bidder is notified when outbid.
 * - The winner and the losers are notified when an auction closes.
 * - Ending-soon notifications are deduplicated (one unread per
 *   client per auction, even if the job runs twice).
 * - The notification endpoints list / mark-read / mark-all-read,
 *   scoped to the owner's own notifications.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them. They rely on
 * QUEUE_CONNECTION=sync in phpunit.xml, so the queued (ShouldQueue)
 * notifications execute synchronously in tests.
 */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function auction(array $overrides = []): Auction
    {
        return Auction::factory()->create($overrides);
    }

    private function verifiedClient(): Client
    {
        return Client::factory()->create(['is_verified' => true]);
    }

    private function bidAs(Client $client, Auction $auction, float $amount)
    {
        Sanctum::actingAs($client, ['*'], 'site');

        return $this->postJson(
            "/api/v1/auctions/Bidding/{$auction->id}/place-bid",
            ['bid_amount' => $amount]
        );
    }

    public function test_outbid_notification_created_for_previous_bidder(): void
    {
        $first = $this->verifiedClient();
        $second = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($first, $auction, 150)->assertStatus(201);
        $this->bidAs($second, $auction, 200)->assertStatus(201);

        $notification = $first->fresh()->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertEquals(OutbidNotification::class, $notification->type);
        $this->assertEquals('outbid', $notification->data['type']);
        $this->assertEquals($auction->id, $notification->data['auction_id']);
        $this->assertEquals(200.0, (float) $notification->data['bid_amount']);

        // The new highest bidder is not notified about their own bid.
        $this->assertCount(0, $second->fresh()->notifications);
    }

    public function test_no_outbid_notification_when_client_outbids_themselves(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($client, $auction, 150)->assertStatus(201);
        $this->bidAs($client, $auction, 200)->assertStatus(201);

        $this->assertCount(0, $client->fresh()->notifications);
    }

    public function test_winner_and_losers_notified_on_close(): void
    {
        $loser = $this->verifiedClient();
        $winner = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($loser, $auction, 150)->assertStatus(201);
        $this->bidAs($winner, $auction, 200)->assertStatus(201);

        $auction->update(['end_time' => now()->subMinute()]);
        (new CloseExpiredAuctions)->handle();

        // Test fixes: since Wave 2-A a close WITH a winner parks the
        // auction in 'awaiting_payment' (an order was created, the
        // winner has 24h to pay) - 'ended' is only for closes with
        // no winner. The Wave 1 version of this test expected
        // 'ended' because orders did not exist yet.
        $this->assertEquals('awaiting_payment', $auction->fresh()->status);
        $this->assertEquals($winner->id, $auction->fresh()->winner_id);

        $won = $winner->fresh()->notifications()->where('type', AuctionWonNotification::class)->first();
        $this->assertNotNull($won);
        $this->assertEquals('won', $won->data['type']);
        $this->assertEquals($auction->id, $won->data['auction_id']);

        $lost = $loser->fresh()->notifications()->where('type', AuctionLostNotification::class)->first();
        $this->assertNotNull($lost);
        $this->assertEquals('lost', $lost->data['type']);
        $this->assertEquals($auction->id, $lost->data['auction_id']);
    }

    public function test_ending_soon_notification_is_deduplicated(): void
    {
        $watcher = $this->verifiedClient();
        $stranger = $this->verifiedClient();
        $auction = $this->auction(['end_time' => now()->addMinutes(30)]);

        Watchlist::create(['client_id' => $watcher->id, 'auction_id' => $auction->id]);

        (new NotifyEndingSoonAuctions)->handle();
        (new NotifyEndingSoonAuctions)->handle();

        $notifications = $watcher->fresh()->notifications()->where('type', AuctionEndingSoonNotification::class)->get();
        $this->assertCount(1, $notifications);
        $this->assertEquals('ending_soon', $notifications->first()->data['type']);
        $this->assertEquals($auction->id, $notifications->first()->data['auction_id']);

        // A client who neither watchlisted nor bid gets nothing.
        $this->assertCount(0, $stranger->fresh()->notifications);
    }

    public function test_notifications_endpoints_list_mark_read_and_read_all(): void
    {
        $client = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($client, $auction, 150)->assertStatus(201);
        $this->bidAs($other, $auction, 200)->assertStatus(201);

        Sanctum::actingAs($client, ['*'], 'site');

        $list = $this->getJson('/api/site/notifications');
        $list->assertStatus(200);
        $list->assertJsonPath('success', true);
        $list->assertJsonPath('meta.total', 1);
        $this->assertEquals('outbid', $list->json('data.0.type'));
        $this->assertNull($list->json('data.0.read_at'));

        $notificationId = $list->json('data.0.id');

        $this->postJson("/api/site/notifications/{$notificationId}/read")
            ->assertStatus(200)
            ->assertJsonPath('data.read_at', fn ($value) => $value !== null);

        $this->postJson('/api/site/notifications/read-all')
            ->assertStatus(200)
            ->assertJsonPath('data.marked_as_read', 0);

        $this->assertNotNull($client->fresh()->notifications()->first()->read_at);
    }

    public function test_marking_another_clients_notification_as_read_returns_404(): void
    {
        $client = $this->verifiedClient();
        $other = $this->verifiedClient();
        $auction = $this->auction(['starting_price' => 100, 'current_price' => null]);

        $this->bidAs($client, $auction, 150)->assertStatus(201);
        $this->bidAs($other, $auction, 200)->assertStatus(201);

        $notificationId = $client->fresh()->notifications()->first()->id;

        Sanctum::actingAs($other, ['*'], 'site');

        $this->postJson("/api/site/notifications/{$notificationId}/read")->assertStatus(404);
    }

    public function test_notifications_list_requires_authentication(): void
    {
        $this->getJson('/api/site/notifications')->assertStatus(401);
    }
}
