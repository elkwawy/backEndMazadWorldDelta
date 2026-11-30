<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave 1 (H2): anti-sniping (soft close).
 *
 * - A bid placed inside the last `extend_minutes` of an auction
 *   extends end_time by extend_minutes (inside the bid transaction).
 * - Total extensions are capped at 30 minutes (total_extended_minutes).
 * - Disabled auctions (anti_sniping_enabled=false) never extend.
 * - A bid far from the end does not extend.
 *
 * NOTE: these tests were written in Wave 1 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class AntiSnipingTest extends TestCase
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

    public function test_bid_in_last_minutes_extends_end_time(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addMinutes(3),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);
        $originalEnd = $auction->end_time->copy();

        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertEquals(5, $originalEnd->diffInMinutes($fresh->end_time, false));
        $this->assertEquals(5, $fresh->total_extended_minutes);
        $this->assertEquals(150.0, (float) $fresh->current_price);
    }

    public function test_total_extension_cap_of_30_minutes_is_respected(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addMinutes(3),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 28,
        ]);
        $originalEnd = $auction->end_time->copy();

        // Medium fixes (M5): PARTIAL extension - 28 + 5 = 33 > 30,
        // so the deadline moves out by only the 2 minutes left
        // under the cap, and total_extended_minutes lands exactly
        // on 30. The bid itself must still succeed.
        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertEquals(2, $originalEnd->diffInMinutes($fresh->end_time, false));
        $this->assertEquals(30, $fresh->total_extended_minutes);
    }

    public function test_no_extension_once_the_30_minute_cap_is_reached(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addMinutes(3),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 30,
        ]);
        $originalEnd = $auction->end_time->copy();

        // Medium fixes (M5): the cap is fully used (30/30), so
        // there is no remainder to extend by - but the bid itself
        // must still succeed.
        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertTrue($fresh->end_time->equalTo($originalEnd));
        $this->assertEquals(30, $fresh->total_extended_minutes);
    }

    public function test_extension_up_to_exactly_30_total_minutes_is_allowed(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addMinutes(3),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 25,
        ]);
        $originalEnd = $auction->end_time->copy();

        // 25 + 5 = 30: exactly at the cap, so it extends.
        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertEquals(5, $originalEnd->diffInMinutes($fresh->end_time, false));
        $this->assertEquals(30, $fresh->total_extended_minutes);
    }

    public function test_disabled_auctions_do_not_extend(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addMinutes(3),
            'anti_sniping_enabled' => false,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);
        $originalEnd = $auction->end_time->copy();

        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertTrue($fresh->end_time->equalTo($originalEnd));
        $this->assertEquals(0, $fresh->total_extended_minutes);
    }

    public function test_bid_far_from_end_does_not_extend(): void
    {
        $client = $this->verifiedClient();
        $auction = $this->auction([
            'starting_price' => 100,
            'current_price' => null,
            'end_time' => now()->addDays(2),
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);
        $originalEnd = $auction->end_time->copy();

        $this->bidAs($client, $auction, 150)->assertStatus(201);

        $fresh = $auction->fresh();
        $this->assertTrue($fresh->end_time->equalTo($originalEnd));
        $this->assertEquals(0, $fresh->total_extended_minutes);
    }

    public function test_anti_sniping_fields_are_visible_in_auction_resource(): void
    {
        $auction = $this->auction([
            'anti_sniping_enabled' => true,
            'extend_minutes' => 5,
            'total_extended_minutes' => 0,
        ]);

        $response = $this->getJson("/api/v1/auctions/showSingleAuction/{$auction->id}");

        $response->assertStatus(200);
        $response->assertJsonPath('data.anti_sniping_enabled', true);
        $response->assertJsonPath('data.extend_minutes', 5);
        $response->assertJsonPath('data.total_extended_minutes', 0);
    }
}
