<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Category;
use App\Models\Client;
use App\Models\FeaturedSeller;
use App\Models\LatestNews;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Round 3 — images are broken across the WHOLE dashboard, not just
 * Latest News. Two root causes:
 *
 *  1. API returned bare storage paths for some image fields
 *     (LatestNews.image, Bid.product_image_url). The dashboard
 *     renders the value as-is in an <img> src, so the browser
 *     resolved it against the dashboard origin and got the SPA
 *     fallback HTML (or 404) instead of an image.
 *  2. The files themselves were gone: two L11 tests ran
 *     PruneStaleData::handle() against the REAL public disk while
 *     the test DB was empty, so every real file looked orphan and
 *     was deleted (see LowFixesTest — now fixed with
 *     Storage::fake). That is how v2 lost every seed image.
 *
 * This test proves, for every image-bearing entity, that the API
 * returns a full absolute /storage/ URL AND that a real file sits
 * behind it (on the real disk, under the public/storage symlink
 * the web server serves). Fixtures live under round3-test/ and
 * are deleted in tearDown, so the test never depends on — and
 * never touches — the QA seed files.
 *
 * Note on "GET the URL returns 200": in the test env there is no
 * web server, so the Laravel test client cannot serve static
 * files under /storage/* (the kernel has no such route). The live
 * 200 is verified against the running QA backend with curl (see
 * CHANGELOG-Round-3.md); here the file-exists assertions are the
 * in-test equivalent.
 */
class Round3ImageUrlsTest extends TestCase
{
    use RefreshDatabase;

    /** @var string[] paths created on the real public disk */
    private array $fixtures = [];

    /** Minimal valid 1x1 JPEG (base64). */
    private const TINY_JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/xAAUAQEAAAAAAAAAAAAAAAAAAAAA/8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAwDAQACEQMRAD8AvwH/2Q==';

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $path) {
            Storage::disk('public')->delete($path);
        }
        $this->fixtures = [];
        parent::tearDown();
    }

    private function fixture(string $path): string
    {
        Storage::disk('public')->put($path, base64_decode(self::TINY_JPEG));
        $this->fixtures[] = $path;

        return $path;
    }

    private function asAdmin(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'password' => 'Password123']);
        Sanctum::actingAs($admin, ['*'], 'api');
    }

    /**
     * The image value must be an absolute URL on this app's host,
     * under /storage/, pointing at a file that really exists —
     * both on the disk and under the public/storage symlink the
     * web server serves.
     */
    private function assertResolvableImageUrl(mixed $value, string $storedPath): void
    {
        $this->assertIsString($value, 'image must be a string URL, not a raw path or null');
        $this->assertStringStartsWith(config('app.url'), $value);
        $this->assertStringContainsString('/storage/', $value);
        $this->assertSame(Storage::disk('public')->url($storedPath), $value);
        $this->assertTrue(Storage::disk('public')->exists($storedPath), "file missing on public disk: {$storedPath}");
        $this->assertFileExists(public_path('storage/'.$storedPath), "file missing under public/storage: {$storedPath}");
    }

    public function test_category_photo_is_an_absolute_url(): void
    {
        $path = $this->fixture('round3-test/cat.jpg');
        $category = Category::create(['name' => 'Round3 Cat', 'photo' => $path]);

        $response = $this->getJson("/api/v1/category/singleCategory/{$category->id}");

        $response->assertOk();
        $this->assertResolvableImageUrl($response->json('data.photo'), $path);
    }

    public function test_auction_images_are_absolute_urls(): void
    {
        $path = $this->fixture('round3-test/auction.jpg');
        $auction = Auction::factory()->create(['images' => [$path]]);

        $response = $this->getJson("/api/v1/auctions/showSingleAuction/{$auction->id}");

        $response->assertOk();
        $images = $response->json('data.images');
        $this->assertIsArray($images);
        $this->assertCount(1, $images);
        $this->assertResolvableImageUrl($images[0], $path);
    }

    public function test_product_image_is_an_absolute_url(): void
    {
        $path = $this->fixture('round3-test/product.jpg');
        $product = Product::create([
            'name' => 'Round3 Product', 'description' => 'd', 'price' => 100, 'stock' => 1, 'image' => $path,
        ]);

        $response = $this->getJson("/api/v1/products/{$product->id}");

        $response->assertOk();
        $this->assertResolvableImageUrl($response->json('data.image'), $path);
    }

    public function test_featured_seller_image_is_an_absolute_url(): void
    {
        $path = $this->fixture('round3-test/seller.jpg');
        $seller = FeaturedSeller::create([
            'name' => 'Round3 Seller', 'status' => 'active', 'startcount' => 5, 'countReviews' => 1, 'image' => $path,
        ]);

        $response = $this->getJson("/api/v1/featured-sellers/show/{$seller->id}");

        $response->assertOk();
        $this->assertResolvableImageUrl($response->json('data.image'), $path);
    }

    public function test_bid_product_image_url_is_an_absolute_url(): void
    {
        $this->asAdmin();
        $path = $this->fixture('round3-test/bid.jpg');
        $auction = Auction::factory()->create(['images' => [$path]]);
        $client = Client::factory()->create(['is_verified' => true]);
        Bid::create([
            'auction_id' => $auction->id, 'client_id' => $client->id,
            'name' => $client->name, 'email' => $client->email, 'phone' => '01000000000',
            'bid_value' => 150, 'payment_method' => 'cash',
            'product_title' => $auction->title, 'product_image_url' => $path,
            'product_price' => 100, 'is_read' => false,
        ]);

        $response = $this->getJson('/api/v1/bids');

        $response->assertOk();
        $rows = $response->json('data');
        $this->assertNotEmpty($rows);
        $this->assertResolvableImageUrl($rows[0]['product_image_url'], $path);
    }

    public function test_latest_news_image_is_an_absolute_url(): void
    {
        $path = $this->fixture('round3-test/news.jpg');
        $news = LatestNews::create([
            'image' => $path, 'title' => 'Round3 News', 'description' => 'd',
            'date' => '2026-11-24', 'published_at' => '2026-11-25 10:00:00',
        ]);

        $response = $this->getJson("/api/v1/LatestNews/show/{$news->id}");

        $response->assertOk();
        $this->assertResolvableImageUrl($response->json('data.image'), $path);
    }
}
