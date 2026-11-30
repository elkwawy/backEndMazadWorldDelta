<?php

namespace App\Services;

use App\Support\UploadDisk;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Phase 3: the single place that stores and deletes uploaded files.
 *
 * - Filenames are UUIDs, so two uploads in the same second can no
 *   longer overwrite each other (the old time().ext pattern in
 *   AuctionController / FeaturedSellerController did exactly that).
 * - Files always go to the upload disk (App\Support\UploadDisk)
 *   via Storage, never to public_path() directly (FeaturedSeller
 *   used to move() files into the webroot, outside Storage).
 * - delete() is null/empty-safe: callers can pass the stored path
 *   (or null) without checking first.
 * - InfinityFree deploy: the disk is env FILESYSTEM_DISK
 *   (default 'public'). With FILESYSTEM_DISK=cloudinary the
 *   stored value stays a bare path ('auctions/uuid.jpg') — on
 *   Cloudinary that path IS the public_id, and UploadDisk::url()
 *   resolves it to the secure delivery URL.
 */
class FileUploadService
{
    public function store(UploadedFile $file, string $dir): string
    {
        $name = Str::uuid()->toString() . '.' . $file->getClientOriginalExtension();

        return $file->storeAs($dir, $name, UploadDisk::disk());
    }

    /**
     * @param  UploadedFile[]  $files
     * @return string[]  Stored paths, in the same order.
     */
    public function storeMany(array $files, string $dir): array
    {
        $paths = [];

        foreach ($files as $file) {
            $paths[] = $this->store($file, $dir);
        }

        return $paths;
    }

    public function delete(?string $path): void
    {
        if ($path !== null && $path !== '') {
            Storage::disk(UploadDisk::disk())->delete($path);
        }
    }

    /** @param  string[]  $paths */
    public function deleteMany(array $paths): void
    {
        foreach ($paths as $path) {
            $this->delete($path);
        }
    }
}
