<?php

namespace Tests\Feature;

use App\Models\Auction;
use App\Models\Category;
use App\Services\FileUploadService;
use App\Support\UploadDisk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * InfinityFree deploy: Cloudinary as the upload disk.
 *
 * - The upload disk is chosen by config filesystems.upload_disk
 *   (env FILESYSTEM_DISK, default 'public'). With 'cloudinary'
 *   every store/delete goes to Cloudinary and every URL the API
 *   returns is a Cloudinary delivery URL.
 * - Stored DB values stay bare paths ('auctions/uuid.jpg') on
 *   BOTH disks: on Cloudinary the path IS the public_id.
 * - No test here ever calls the real Cloudinary API:
 *   Storage::fake() swaps the disk for a local testing disk,
 *   and UploadDisk::url() for cloudinary is pure string building
 *   (the adapter's own getUrl() would call the Admin API per
 *   URL, which is why the helper never uses it).
 */
class CloudinaryUploadTest extends TestCase
{
    use RefreshDatabase;

    private function useDisk(string $disk): void
    {
        config()->set('filesystems.upload_disk', $disk);
    }

    public function test_upload_disk_defaults_to_public(): void
    {
        $this->assertSame('public', config('filesystems.upload_disk'));
    }

    public function test_store_writes_to_public_disk_and_returns_bare_path(): void
    {
        Storage::fake('public');
        $this->useDisk('public');

        $path = app(FileUploadService::class)->store(
            UploadedFile::fake()->image('photo.jpg'), 'auctions'
        );

        $this->assertStringNotContainsString('http', $path);
        $this->assertStringStartsWith('auctions/', $path);
        Storage::disk('public')->assertExists($path);
        // A faked public disk returns a relative /storage URL;
        // the point is the URL is local storage, not Cloudinary.
        $url = UploadDisk::url($path);
        $this->assertStringContainsString('/storage/auctions/', $url);
        $this->assertStringNotContainsString('cloudinary', $url);
        $this->assertStringEndsWith($path, $url);
    }

    public function test_store_writes_to_cloudinary_disk_when_configured(): void
    {
        Storage::fake('cloudinary');
        $this->useDisk('cloudinary');

        $path = app(FileUploadService::class)->store(
            UploadedFile::fake()->image('photo.jpg'), 'auctions'
        );

        $this->assertStringNotContainsString('http', $path);
        $this->assertStringStartsWith('auctions/', $path);
        Storage::disk('cloudinary')->assertExists($path);
    }

    public function test_delete_removes_from_cloudinary_disk(): void
    {
        Storage::fake('cloudinary');
        $this->useDisk('cloudinary');

        $service = app(FileUploadService::class);
        $path = $service->store(UploadedFile::fake()->image('photo.jpg'), 'news');

        $service->delete($path);

        Storage::disk('cloudinary')->assertMissing($path);
        $service->delete(null);
        $service->delete('');
    }

    public function test_cloudinary_url_is_built_without_network(): void
    {
        $this->useDisk('cloudinary');
        config()->set('filesystems.disks.cloudinary.cloud', 'demo-cloud');

        $this->assertSame(
            'https://res.cloudinary.com/demo-cloud/image/upload/auctions/abc.jpg',
            UploadDisk::url('auctions/abc.jpg')
        );
        $this->assertNull(UploadDisk::url(null));
        $this->assertNull(UploadDisk::url(''));
    }

    public function test_cloudinary_url_falls_back_to_parsing_cloudinary_url(): void
    {
        $this->useDisk('cloudinary');
        config()->set('filesystems.disks.cloudinary.cloud', '');
        config()->set('filesystems.disks.cloudinary.url', 'cloudinary://key123:secret456@parsed-cloud');

        $this->assertSame(
            'https://res.cloudinary.com/parsed-cloud/image/upload/news/x.jpg',
            UploadDisk::url('news/x.jpg')
        );
    }

    public function test_cloudinary_url_throws_without_cloud_name(): void
    {
        $this->useDisk('cloudinary');
        config()->set('filesystems.disks.cloudinary.cloud', '');
        config()->set('filesystems.disks.cloudinary.url', '');

        $this->expectException(\RuntimeException::class);

        UploadDisk::url('auctions/abc.jpg');
    }

    public function test_model_accessors_return_cloudinary_urls(): void
    {
        $this->useDisk('cloudinary');
        config()->set('filesystems.disks.cloudinary.cloud', 'demo-cloud');

        $category = Category::factory()->create(['photo' => 'categories/cat.jpg']);
        $this->assertSame(
            'https://res.cloudinary.com/demo-cloud/image/upload/categories/cat.jpg',
            $category->fresh()->photo
        );

        $auction = Auction::factory()->create(['images' => ['auctions/a.jpg']]);
        $this->assertSame(
            ['https://res.cloudinary.com/demo-cloud/image/upload/auctions/a.jpg'],
            $auction->fresh()->images
        );
    }

    public function test_model_accessors_still_return_local_urls_on_public_disk(): void
    {
        $this->useDisk('public');

        $category = Category::factory()->create(['photo' => 'categories/cat.jpg']);
        $this->assertSame(config('app.url').'/storage/categories/cat.jpg', $category->fresh()->photo);
    }
}
