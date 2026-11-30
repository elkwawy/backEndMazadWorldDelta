<?php

namespace Tests\Feature;

use App\Models\Auction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 4: the Phase 3 envelope + pagination, as executable tests.
 *
 * - A list endpoint returns {success: true, data: [...], meta: {...}}.
 * - Default page size is 15.
 * - per_page is capped at 100 (per_page=500 returns meta.per_page 100).
 *
 * NOTE: these tests were written in Phase 4 but NEVER executed here
 * (no PHP in the working environment). Run `php artisan test` on
 * staging / in CI before trusting them.
 */
class EnvelopePaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_returns_envelope_with_pagination_meta(): void
    {
        Auction::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/auctions/show');

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonStructure([
            'data',
            'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
        ]);
        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.per_page', 15);
        $response->assertJsonPath('meta.total', 3);
        $this->assertCount(3, $response->json('data'));
    }

    public function test_per_page_is_capped_at_100(): void
    {
        Auction::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/auctions/show?per_page=500');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.per_page', 100);
    }

    public function test_per_page_is_respected(): void
    {
        Auction::factory()->count(3)->create();

        $response = $this->getJson('/api/v1/auctions/show?per_page=2');

        $response->assertStatus(200);
        $response->assertJsonPath('meta.per_page', 2);
        $response->assertJsonPath('meta.last_page', 2);
        $response->assertJsonPath('meta.total', 3);
        $this->assertCount(2, $response->json('data'));
    }
}
