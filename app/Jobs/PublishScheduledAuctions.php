<?php

namespace App\Jobs;

use App\Http\Controllers\AnalyticsController;
use App\Models\Auction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wave Final (A5) - Publish scheduled auctions.
 *
 * Runs from the scheduler every minute (see routes/console.php).
 * A 'scheduled' auction goes 'active' once BOTH its
 * published_at and its start_time have passed. If start_time is
 * still in the future, the auction stays scheduled - the publish
 * time alone is not enough (a scheduled auction must never go
 * live before its own start_time). Auctions with a NULL
 * start_time are treated as already started (same convention as
 * BidService); a NULL published_at never publishes (a scheduled
 * auction always has one - the publish endpoint sets it).
 *
 * The job is idempotent: re-running it only touches auctions
 * that are still 'scheduled'.
 *
 * Medium fixes (M24): each publish runs inside a transaction
 * with lockForUpdate() and re-checks the status AND both times
 * after acquiring the lock - the old plain save() could race the
 * manual publish endpoint (or a second worker) and publish an
 * auction whose start_time had just been moved, or publish the
 * same auction twice. Same pattern as CloseExpiredAuctions.
 */
class PublishScheduledAuctions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        $publishedAny = false;

        Auction::where('status', 'scheduled')
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->where(function ($query) {
                $query->whereNull('start_time')
                    ->orWhere('start_time', '<=', now());
            })
            ->chunkById(100, function ($auctions) use (&$publishedAny) {
                foreach ($auctions as $auction) {
                    $published = DB::transaction(function () use ($auction) {
                        $locked = Auction::where('id', $auction->id)->lockForUpdate()->first();

                        if (! $locked || $locked->status !== 'scheduled') {
                            return false;
                        }

                        // Re-check after acquiring the lock.
                        if ($locked->published_at === null || $locked->published_at->isFuture()) {
                            return false;
                        }

                        if ($locked->start_time !== null && $locked->start_time->isFuture()) {
                            return false;
                        }

                        $locked->status = 'active';
                        $locked->save();

                        return true;
                    });

                    $publishedAny = $publishedAny || $published;
                }
            });

        // Medium fixes (M19): publishing changes the analytics
        // numbers (scheduled -> active) - forget the cached
        // overview once, when at least one auction went live.
        if ($publishedAny) {
            Cache::forget(AnalyticsController::CACHE_KEY);
        }
    }
}
