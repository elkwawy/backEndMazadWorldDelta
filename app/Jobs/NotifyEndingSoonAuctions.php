<?php

namespace App\Jobs;

use App\Models\Auction;
use App\Models\Client;
use App\Notifications\AuctionEndingSoonNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Wave 1 (E1) - Notify clients about auctions ending within the
 * next hour.
 *
 * Runs from the scheduler every hour (see routes/console.php).
 * For each still-'active' auction with end_time in the next hour,
 * notify the distinct clients who watchlisted it (E4) OR bid on
 * it. Dedup: a client who already has an UNREAD
 * AuctionEndingSoonNotification for that auction is skipped, so
 * one auction produces at most one unread ending-soon notification
 * per client (the check is done in PHP on the unread rows, not
 * with a JSON query, so it works identically on MySQL and SQLite).
 *
 * Respects config('notifications.enabled'): when false, nothing is
 * dispatched at all.
 */
class NotifyEndingSoonAuctions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        if (! config('notifications.enabled')) {
            return;
        }

        // Medium fixes (M9): the window also catches auctions that
        // ENTERED their last hour during an outage. The old window
        // (end_time in (now, now+1h]) only ever saw auctions ending
        // in the next hour - an auction whose last hour passed
        // while the scheduler was down was never notified at all.
        // The window now reaches 24 hours BACK as well (end_time >
        // now - 24h), but only still-'active' auctions qualify:
        // an auction the close job already ended is not "ending
        // soon" anymore, it is ended. The existing dedup
        // (alreadyNotified - one UNREAD notification per client
        // per auction) makes the wider window safe: a client is
        // never notified twice for the same auction, however many
        // runs see it. A watermark (remembering the last processed
        // auction id) would be the cleaner fix - it stays future
        // work (see the changelog).
        //
        // Medium fixes (M7): chunked, so a big auction table is
        // never loaded into memory at once.
        Auction::where('status', 'active')
            ->whereNotNull('end_time')
            ->where('end_time', '>', now()->subHours(24))
            ->where('end_time', '<=', now()->addHour())
            ->chunkById(100, function ($auctions) {
                foreach ($auctions as $auction) {
                    $this->notifyAuction($auction);
                }
            });
    }

    /**
     * Notify the watchers / bidders of one ending-soon auction.
     * Extracted from handle() for the chunkById loop.
     */
    private function notifyAuction(Auction $auction): void
    {
        $clientIds = $auction->watchlists()->pluck('client_id')
            ->merge(
                $auction->bids()->whereNotNull('client_id')->distinct()->pluck('client_id')
            )
            ->unique();

        foreach ($clientIds as $clientId) {
            $client = Client::find($clientId);

            if (! $client) {
                continue;
            }

            if ($this->alreadyNotified($client, $auction)) {
                continue;
            }

            $client->notify(new AuctionEndingSoonNotification($auction));
        }
    }

    private function alreadyNotified(Client $client, Auction $auction): bool
    {
        return $client->unreadNotifications()
            ->where('type', AuctionEndingSoonNotification::class)
            ->get()
            ->contains(fn ($notification) => ($notification->data['auction_id'] ?? null) == $auction->id);
    }
}
