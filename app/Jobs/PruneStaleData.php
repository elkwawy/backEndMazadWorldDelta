<?php

namespace App\Jobs;

use App\Models\Auction;
use App\Models\AutoBid;
use App\Models\Bid;
use App\Models\Category;
use App\Models\FeaturedSeller;
use App\Models\LatestNews;
use App\Models\Product;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Low fixes (L11): weekly maintenance - the data that
 * accumulates silently and is never cleaned by any other job.
 *
 * Three cleanups, all idempotent (safe to run twice, safe to
 * run on a schedule that was down for weeks):
 *
 *   1. Auto-bids on closed auctions are deactivated
 *      (is_active = false). An auto-bid row is only meaningful
 *      while its auction is 'active'; the endpoints delete the
 *      row instead of pausing it, so without this job a
 *      finished auction's auto-bids stayed `is_active = true`
 *      forever. This is also the documented answer to the L8
 *      note about the is_active flags: auto-bid deactivation
 *      happens HERE, not through an endpoint. Price alerts
 *      need no equivalent: their endpoint deletes the row.
 *   2. Orphan files under storage/app/public are deleted -
 *      files no model references anymore (a failed create
 *      that predates the M8 cleanup, a deleted auction whose
 *      images were missed, a stale upload). The referenced
 *      set is collected from every model that stores a file
 *      path (auctions, categories, products, featured
 *      sellers, latest news, bid snapshots). Paths are
 *      normalised before comparing (a stored path is
 *      'auctions/uuid.jpg'; a value that came back as a URL
 *      or a '/storage/...' path is normalised to the same
 *      form, and external URLs are ignored entirely).
 *      Dotfiles (e.g. storage/framework's .gitignore) are
 *      never deleted.
 *   3. Notifications older than 90 days are deleted. This is
 *      CLEANUP, not archival: nothing is copied to a separate
 *      table, and a notification older than 90 days is
 *      considered read-and-forgotten by definition. If the
 *      business later needs an audit trail, that is a new
 *      feature (archive table), not this job.
 *
 * Runs weekly from the scheduler (see routes/console.php).
 * The counts are logged, not returned anywhere - there is no
 * endpoint for this job.
 */
class PruneStaleData implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $deactivated = $this->deactivateEndedAutoBids();
        $deletedFiles = $this->deleteOrphanFiles();
        $deletedNotifications = $this->deleteOldNotifications();

        Log::info("PruneStaleData: deactivated {$deactivated} auto-bid(s), deleted {$deletedFiles} orphan file(s), deleted {$deletedNotifications} notification(s) older than 90 days.");
    }

    /**
     * Auto-bids whose auction is closed (ended / awaiting
     * payment / completed) can never bid again - deactivate.
     */
    private function deactivateEndedAutoBids(): int
    {
        return AutoBid::where('is_active', true)
            ->whereHas('auction', fn ($query) => $query->whereIn('status', ['ended', 'awaiting_payment', 'completed']))
            ->update(['is_active' => false]);
    }

    /**
     * Every file on the public disk that no model references.
     */
    private function deleteOrphanFiles(): int
    {
        $referenced = collect();

        foreach (Auction::cursor() as $auction) {
            $referenced->push(...$auction->storedImagePaths());
        }

        $referenced = $referenced
            ->merge(Category::whereNotNull('photo')->pluck('photo'))
            ->merge(Product::whereNotNull('image')->pluck('image'))
            ->merge(FeaturedSeller::whereNotNull('image')->pluck('image'))
            ->merge(LatestNews::whereNotNull('image')->pluck('image'))
            ->merge(Bid::whereNotNull('product_image_url')->pluck('product_image_url'))
            ->map(fn ($path) => $this->normalisePath($path))
            ->filter()
            ->unique()
            ->flip();

        $deleted = 0;

        foreach (Storage::disk('public')->allFiles() as $file) {
            // Never touch dotfiles (.gitignore and friends).
            if (str_starts_with(basename($file), '.')) {
                continue;
            }

            if (! isset($referenced[$file])) {
                Storage::disk('public')->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Notifications older than 90 days - cleanup, not archival
     * (see the class docblock).
     */
    private function deleteOldNotifications(): int
    {
        return DB::table('notifications')
            ->where('created_at', '<', now()->subDays(90))
            ->delete();
    }

    /**
     * Normalise a stored file reference to the form
     * Storage::disk('public')->allFiles() returns
     * ('auctions/uuid.jpg'). External URLs are ignored (they
     * are not files on this disk), and a '/storage/...' or
     * 'storage/...' prefix is stripped.
     */
    private function normalisePath(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (str_contains($path, '://')) {
            return null;
        }

        $path = preg_replace('#^/?storage/#', '', $path);

        return ltrim((string) $path, '/') ?: null;
    }
}
