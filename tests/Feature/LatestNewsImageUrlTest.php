<?php

namespace Tests\Feature;

use App\Models\LatestNews;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round 3 — Latest News thumbnails 404.
 *
 * Root cause: LatestNews stores the image as a relative path on the
 * public disk (e.g. 'news/test.jpg'), but LatestNewsResource returned
 * that raw string. The dashboard renders `image` as-is in an <img>
 * src, so the browser resolved it against the dashboard origin
 * (http://127.0.0.1:4173/news/test.jpg) instead of the API host —
 * 404 on every thumbnail. ProductResource / FeaturedSellerResource
 * already return Storage::disk('public')->url(...); news now does
 * the same.
 *
 * Note on the "GET the URL returns 200" check: in the test env
 * there is no web server, so the Laravel test client cannot serve
 * static files under /storage/* (the kernel has no such route and
 * correctly returns 404). The resolvable-URL guarantee is therefore
 * asserted here as: absolute URL + the file really exists on the
 * public disk at the stored path. The live 200 is verified against
 * the running QA backend (curl http://127.0.0.1:8000/storage/…
 * returns 200 image/jpeg).
 */
class LatestNewsImageUrlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The fixture path 'news/test.jpg' is only a stored string;
        // the file itself must exist on the public disk, otherwise
        // assertAbsoluteStorageUrl()'s exists() check depends on
        // leftover seed files on the real disk. Create it here (and
        // remove it in tearDown) so the suite is green regardless
        // of disk state. NOTE: do NOT Storage::fake() the disk here
        // — the fake disk has no URL configured, so url() returns a
        // relative path ('/storage/...') and the absolute-URL
        // assertions below would fail.
        Storage::disk('public')->put('news/test.jpg', 'fake-image-bytes');
    }

    protected function tearDown(): void
    {
        Storage::disk('public')->delete('news/test.jpg');

        parent::tearDown();
    }

    private function news(array $overrides = []): LatestNews
    {
        return LatestNews::create(array_merge([
            'image' => 'news/test.jpg',
            'title' => 'Test news',
            'description' => 'Test description',
            'date' => '2026-11-24',
            'published_at' => '2026-11-25 10:00:00',
        ], $overrides));
    }

    private function assertAbsoluteStorageUrl(?string $image, string $storedPath): void
    {
        $this->assertNotNull($image, 'image must not be null when a path is stored');
        $this->assertStringStartsWith(config('app.url'), $image);
        $this->assertStringContainsString('/storage/', $image);
        $this->assertSame(Storage::disk('public')->url($storedPath), $image);
        // The file behind the URL must really exist on the public disk,
        // otherwise the absolute URL would still 404 when served.
        $this->assertTrue(Storage::disk('public')->exists($storedPath));
    }

    public function test_index_returns_image_as_absolute_url(): void
    {
        $this->news();

        $response = $this->getJson('/api/v1/LatestNews');

        $response->assertOk();
        $this->assertAbsoluteStorageUrl($response->json('data.0.image'), 'news/test.jpg');
    }

    public function test_show_returns_image_as_absolute_url(): void
    {
        $item = $this->news();

        $response = $this->getJson("/api/v1/LatestNews/show/{$item->id}");

        $response->assertOk();
        $this->assertAbsoluteStorageUrl($response->json('data.image'), 'news/test.jpg');
    }

    public function test_store_returns_image_as_absolute_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'Password123']);
        Sanctum::actingAs($admin, ['*'], 'api');

        $response = $this->postJson('/api/v1/LatestNews/create', [
            'image' => 'news/test.jpg',
            'title' => 'Created news',
            'description' => 'Created description',
        ]);

        $response->assertCreated();
        $this->assertAbsoluteStorageUrl($response->json('data.image'), 'news/test.jpg');
    }

    public function test_news_without_image_returns_null_image(): void
    {
        $item = $this->news(['image' => null]);

        $response = $this->getJson("/api/v1/LatestNews/show/{$item->id}");

        $response->assertOk();
        $this->assertNull($response->json('data.image'));
    }
}
