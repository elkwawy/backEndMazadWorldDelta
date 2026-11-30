<?php

namespace App\Jobs;

use App\Models\Auction;
use App\Models\Client;
use App\Models\PriceAlert;
use App\Notifications\PriceAlertNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Wave Final (I2) - Check new auctions against price alerts.
 *
 * Runs from the scheduler every hour (see routes/console.php).
 * For each auction created in the last hour that is still
 * 'active', find the active alerts it matches:
 *   - the alert's category matches the auction's category (or
 *     the alert has no category - it matches any category);
 *   - the alert's keyword appears in the auction title or
 *     description (or the alert has no keyword);
 *   - the price in force (current_price, or starting_price when
 *     the auction has no bids yet) is at or below the alert's
 *     max_price.
 * Each matching alert owner is notified once per auction.
 *
 * Dedup: a client who already has a PriceAlertNotification for
 * that auction is skipped - one auction produces at most one
 * price-alert notification per client, even if several of their
 * alerts match it, and even if the job runs twice. The check is
 * done in PHP on the client's notification rows (not with a JSON
 * query), so it works identically on MySQL and SQLite - the same
 * pattern as NotifyEndingSoonAuctions, except that ANY earlier
 * notification counts here (not just unread ones): a price alert
 * is a one-time event per auction, not a recurring reminder.
 *
 * Respects config('notifications.enabled'): when false, nothing
 * is dispatched at all.
 */
class CheckPriceAlerts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        if (! config('notifications.enabled')) {
            return;
        }

        // Medium fixes (M9): the window is 25 hours, not 1 hour.
        // The job runs hourly, so a 1-hour window missed every
        // auction created during an outage longer than an hour
        // (the scheduler or the queue was down, the auction was
        // created, the next run only looked at the last hour).
        // 25 hours covers a full day of outage plus the normal
        // hourly cadence. The existing dedup (alreadyNotified -
        // one price-alert notification per client per auction, ever)
        // makes the wider window safe: an auction is never
        // notified twice, however many runs see it. A watermark
        // (remembering the last processed auction id) would be the
        // cleaner fix - it stays future work (see the changelog).
        //
        // Medium fixes (M7): chunked, so a big auction table is
        // never loaded into memory at once.
        Auction::where('status', 'active')
            ->where('created_at', '>=', now()->subHours(25))
            ->chunkById(100, function ($auctions) {
                foreach ($auctions as $auction) {
                    $this->checkAuction($auction);
                }
            });
    }

    /**
     * Match one auction against the active price alerts.
     * Extracted from handle() for the chunkById loop.
     */
    private function checkAuction(Auction $auction): void
    {
        // Low fixes (L8): the price in force comes from the
        // model helper now (NULL when the auction has no price
        // at all - the auction is skipped then, as before).
        $price = $auction->effectivePrice();

        if ($price === null) {
            return;
        }

        $alerts = PriceAlert::where('is_active', true)
            ->where('max_price', '>=', (float) $price)
            ->where(function ($query) use ($auction) {
                $query->whereNull('category_id')
                    ->orWhere('category_id', $auction->category_id);
            })
            ->with('client')
            ->get();

        foreach ($alerts as $alert) {
            if ($alert->keyword !== null && $alert->keyword !== '') {
                $haystack = ($auction->title ?? '').' '.($auction->description ?? '');

                if (stripos($haystack, $alert->keyword) === false) {
                    continue;
                }
            }

            $client = $alert->client;

            if (! $client) {
                continue;
            }

            if ($this->alreadyNotified($client, $auction)) {
                continue;
            }

            $client->notify(new PriceAlertNotification($alert, $auction));
        }
    }

    private function alreadyNotified(Client $client, Auction $auction): bool
    {
        return $client->notifications()
            ->where('type', PriceAlertNotification::class)
            ->get()
            ->contains(fn ($notification) => ($notification->data['auction_id'] ?? null) == $auction->id);
    }
}
