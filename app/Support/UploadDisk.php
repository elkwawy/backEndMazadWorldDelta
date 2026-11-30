<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * InfinityFree deploy: the single place that knows WHERE uploaded
 * files live and how their public URL is built.
 *
 * - The upload disk is chosen by env FILESYSTEM_DISK (config
 *   filesystems.upload_disk), default 'public' — the local disk
 *   the app has always used. Set FILESYSTEM_DISK=cloudinary on
 *   InfinityFree and every upload/delete/URL in the app switches
 *   to Cloudinary with no other code change.
 * - Stored DB values stay bare paths (e.g. 'auctions/uuid.jpg')
 *   on BOTH disks: on Cloudinary the path IS the public_id, and
 *   url() resolves it to the secure delivery URL. Never store a
 *   full URL in the database — the read side (resources, model
 *   accessors) must be able to tell a stored path from a URL.
 */
class UploadDisk
{
    public static function disk(): string
    {
        return (string) config('filesystems.upload_disk', 'public');
    }

    /**
     * Public URL for a stored path, or null for an empty value.
     *
     * On the public disk this is exactly
     * Storage::disk('public')->url() as before. On Cloudinary it
     * is built directly as the delivery URL — deliberately NOT
     * Storage::disk('cloudinary')->url(): the cloudinary adapter's
     * getUrl() calls the Cloudinary Admin API over HTTP for EVERY
     * URL, so one API list page would fire dozens of admin calls.
     * The delivery URL needs no network at all:
     * https://res.cloudinary.com/{cloud}/image/upload/{path}
     * (the version segment is optional — Cloudinary serves the
     * latest asset without it).
     */
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (static::disk() === 'cloudinary') {
            return static::cloudinaryUrl($path);
        }

        return Storage::disk(static::disk())->url($path);
    }

    /**
     * Delivery URL for a stored Cloudinary path (the path IS the
     * public_id, e.g. 'auctions/uuid.jpg'). The cloud name comes
     * from the cloudinary disk config (CLOUDINARY_CLOUD_NAME),
     * falling back to parsing CLOUDINARY_URL.
     */
    public static function cloudinaryUrl(string $path): string
    {
        $cloud = (string) config('filesystems.disks.cloudinary.cloud', '');

        if ($cloud === '') {
            $url = (string) config('filesystems.disks.cloudinary.url', '');

            if (preg_match('#cloudinary://[^:]+:[^@]+@([^/]+)#', $url, $m) === 1) {
                $cloud = $m[1];
            }
        }

        if ($cloud === '') {
            throw new \RuntimeException('Cloudinary cloud name is not configured (CLOUDINARY_CLOUD_NAME or CLOUDINARY_URL).');
        }

        return 'https://res.cloudinary.com/'.$cloud.'/image/upload/'.ltrim($path, '/');
    }
}
