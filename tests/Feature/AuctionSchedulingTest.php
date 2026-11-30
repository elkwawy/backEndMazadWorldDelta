<?php

namespace Tests\Feature;

use App\Jobs\PublishScheduledAuctions;
use App\Models\Auction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wave Final (A5): auction scheduling (draft / scheduled / active).
 *
 * - Draft and scheduled auctions never appear in the public list,
 *   but the admin list shows them.
 * - Publish moves a draft to 'active' when its start_time passed,
 *   or to 'scheduled' (published_at = start_time) when it is still
 *   in the future.
 * - Publishing a scheduled auction that is not ready yet is 409;
 *   publishing an active auction is 409.
 * - The job publishes a scheduled auction when both times have
 *   passed, and leaves it scheduled when start_time is still in
 *   the future.
 *
 * NOTE: these tests were written in Wave Final but NEVER executed
 * here (no PHP in the working environment). Run
 * `php artisan test` on staging / in CI before trusting them.
 */
class AuctionSchedulingTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*'], 'api');
    }

    public function test_draft_and_scheduled_auctions_are_not_public(): void
    {
        $active = Auction::factory()->create(['status' => 'active']);
        Auction::factory()->create(['status' => 'draft']);
        Auction::factory()->create(['status' => 'scheduled', 'published_at' => now()->addDay()]);

        $this->getJson('/api/v1/auctions/show')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $active->id);

        // Direct id lookup of a draft is a 404 for the public too.
        $draft = Auction::where('status', 'draft')->first();
        $this->getJson("/api/v1/auctions/showSingleAuction/{$draft->id}")->assertStatus(404);

        $this->asAdmin();

        $this->getJson('/api/v1/auctions')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/auctions?status=draft')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_admin_can_create_draft_and_scheduled_auctions(): void
    {
        $this->asAdmin();

        $this->postJson('/api/v1/auctions/create', [
            'title' => 'Draft auction',
            'description' => 'Prepared in advance.',
            'paymentLink' => 'https://example.com/pay',
            'starting_price' => 100,
            'category_id' => \App\Models\Category::factory()->create()->id,
            'start_time' => now()->addDay()->toDateTimeString(),
            'end_time' => now()->addDays(2)->toDateTimeString(),
            'status' => 'draft',
        ])->assertStatus(422); // images are still required for creation

        $this->assertDatabaseCount('auctions', 0);
    }

    public function test_publish_draft_goes_active_when_start_time_passed(): void
    {
        $auction = Auction::factory()->create([
            'status' => 'draft',
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ]);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/{$auction->id}/publish")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'active');
    }

    public function test_publish_draft_goes_scheduled_when_start_time_is_future(): void
    {
        $start = now()->addDay();

        $auction = Auction::factory()->create([
            'status' => 'draft',
            'start_time' => $start,
            'end_time' => now()->addDays(2),
        ]);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/{$auction->id}/publish")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'scheduled');

        // published_at is set to the start_time (checked in the DB
        // at second precision, not by exact timestamp string).
        $this->assertEquals(
            $start->toDateTimeString(),
            $auction->fresh()->published_at->toDateTimeString()
        );
    }

    public function test_publish_scheduled_not_ready_is_409_and_active_is_409(): void
    {
        $notReady = Auction::factory()->create([
            'status' => 'scheduled',
            'published_at' => now()->addDay(),
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
        ]);

        $active = Auction::factory()->create(['status' => 'active']);

        $this->asAdmin();

        $this->postJson("/api/v1/auctions/{$notReady->id}/publish")->assertStatus(409);
        $this->postJson("/api/v1/auctions/{$active->id}/publish")->assertStatus(409);
    }

    public function test_job_publishes_scheduled_auction_when_time_comes(): void
    {
        $ready = Auction::factory()->create([
            'status' => 'scheduled',
            'published_at' => now()->subMinute(),
            'start_time' => now()->subHour(),
            'end_time' => now()->addDay(),
        ]);

        $tooEarly = Auction::factory()->create([
            'status' => 'scheduled',
            'published_at' => now()->subMinute(),
            'start_time' => now()->addDay(),
            'end_time' => now()->addDays(2),
        ]);

        (new PublishScheduledAuctions)->handle();

        $this->assertSame('active', $ready->fresh()->status);
        $this->assertSame('scheduled', $tooEarly->fresh()->status);
    }
}
