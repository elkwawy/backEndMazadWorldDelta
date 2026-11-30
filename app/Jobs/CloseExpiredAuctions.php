<?php

namespace App\Jobs;

use App\Http\Controllers\AnalyticsController;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Notifications\AuctionLostNotification;
use App\Notifications\AuctionWonNotification;
use App\Notifications\ReserveNotMetNotification;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase 1 - Close auctions whose end_time has passed.
 *
 * Runs from the scheduler every minute (see app/Console/Kernel.php).
 * For each still-'active' auction with end_time <= now():
 *   - inside a transaction with a row lock, re-check status and
 *     end_time (a bid placed in the same instant must not be lost);
 *   - the winner is the highest bid; ties are broken by earliest
 *     bid (created_at, then id);
 *   - status becomes 'ended' and winner_id is set (NULL when the
 *     auction received no bids).
 *
 * Wave 2-A (E6) - reserve price: when reserve_price is set and the
 * highest bid is below it, there is NO winner and NO order: status
 * becomes 'ended', winner_id stays NULL, and every distinct bidder
 * is notified that the reserve was not met (after the commit).
 *
 * Wave 2-A (E2) - winner checkout: when the reserve is met (or
 * there is no reserve), the order is created INSIDE the same close
 * transaction via OrderService (24h payment deadline, commission
 * from the platform settings), the auction status becomes
 * 'awaiting_payment' (new status) instead of 'ended', and the
 * winner notification carries the order id + payment deadline.
 *
 * Auctions with a NULL end_time never close (pre-existing data
 * quality issue, see CHANGELOG-Phase-1). The job is idempotent:
 * re-running it only touches auctions that are still 'active'.
 *
 * NOTE: with QUEUE_CONNECTION=sync (the project default) the job
 * runs immediately when the scheduler dispatches it. The server
 * must still run the Laravel scheduler for this to happen at all:
 * a cron entry `* * * * * php /path/to/artisan schedule:run`.
 *
 * Critical fix C2: the highest-bid query ignores orphan bids
 * (client_id NULL - legacy rows, or a deleted client via
 * nullOnDelete). Without the whereNotNull() below,
 * Client::findOrFail(null) threw inside the transaction and the
 * exception aborted the whole chunk (up to 100 auctions). On top
 * of that, each auction is now processed inside its own
 * try/catch, so one bad auction can never stop the rest of the
 * batch again.
 */
class CloseExpiredAuctions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Auction::where('status', 'active')
            ->where('end_time', '<=', now())
            ->chunkById(100, function ($auctions) {
                foreach ($auctions as $auction) {
                    // Critical fix C2: one auction failing (bad
                    // legacy data, a notification error, ...) must
                    // never stop the rest of the batch. Log it and
                    // move on to the next auction.
                    try {
                        $this->closeOneAuction($auction);
                    } catch (\Throwable $e) {
                        Log::warning('CloseExpiredAuctions: skipping auction '.$auction->id.' after error: '.$e->getMessage());
                    }
                }
            });
    }

    /**
     * Close a single expired auction (transaction + notifications).
     * Extracted from handle() for the C2 per-auction try/catch.
     */
    private function closeOneAuction(Auction $auction): void
    {
        // Wave 1 (E1): the close result, captured inside
        // the transaction and notified on AFTER it commits
        // (see below) - never inside it.
        $closed = null;

        DB::transaction(function () use ($auction, &$closed) {
            $locked = Auction::where('id', $auction->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'active') {
                return;
            }

            // Re-check after acquiring the lock.
            if ($locked->end_time !== null && $locked->end_time->isFuture()) {
                return;
            }

            // Critical fix C2: ignore orphan bids
            // (client_id NULL - legacy rows, or a deleted
            // client via nullOnDelete). Without this,
            // Client::findOrFail(null) below threw inside
            // the transaction and aborted the whole chunk.
            // Low fixes (L8): the highest-bid ordering lives
            // in Auction::highestBidQuery now.
            $highest = $locked->highestBidQuery()
                ->whereNotNull('client_id')
                ->first();

            // No bids at all: ends with no winner, as
            // before (no order, no notifications).
            if (! $highest) {
                $locked->status = 'ended';
                $locked->winner_id = null;
                $locked->save();

                $closed = [
                    'auction' => $locked->fresh(),
                    'winner_id' => null,
                    'reserve_not_met' => false,
                    'order_id' => null,
                    'payment_deadline' => null,
                ];

                return;
            }

            // Wave 2-A (E6): reserve not met - no winner,
            // no order. The auction simply ends.
            if ($locked->reserve_price !== null
                && (float) $highest->bid_value < (float) $locked->reserve_price
            ) {
                $locked->status = 'ended';
                $locked->winner_id = null;
                $locked->save();

                $closed = [
                    'auction' => $locked->fresh(),
                    'winner_id' => null,
                    'reserve_not_met' => true,
                    'order_id' => null,
                    'payment_deadline' => null,
                ];

                return;
            }

            // Wave 2-A (E2): reserve met (or no reserve).
            // Create the order inside this same
            // transaction, then park the auction in
            // 'awaiting_payment' until the winner pays
            // (or the 24h deadline expires - see
            // ExpireUnpaidOrders).
            $order = app(OrderService::class)->createOrderForWinner(
                $locked,
                Client::findOrFail($highest->client_id),
                (float) $highest->bid_value
            );

            $locked->status = 'awaiting_payment';
            $locked->winner_id = $highest->client_id;
            $locked->save();

            $closed = [
                'auction' => $locked->fresh(),
                'winner_id' => $highest->client_id,
                'reserve_not_met' => false,
                'order_id' => $order->id,
                'payment_deadline' => $order->payment_deadline->toDateTimeString(),
            ];
        });

        $this->notifyClosedAuction($closed);

        // Medium fixes (M19): a close changes the analytics
        // numbers (auction status, orders created, revenue) - the
        // cached overview is forgotten so the next call
        // recomputes. $closed is null when the auction was already
        // handled by another run, so nothing is forgotten then.
        if ($closed !== null) {
            Cache::forget(AnalyticsController::CACHE_KEY);
        }
    }

    /**
     * Wave 1 (E1) + Wave 2-A (E2/E6): notify the outcome of one
     * closed auction. Runs AFTER the close transaction committed:
     *   - reserve not met: every distinct bidder gets a
     *     "reserve_not_met" notification (no winner, no losers);
     *   - winner: a "won" notification WITH the order id and the
     *     payment deadline; every distinct losing bidder gets a
     *     "lost" one.
     * An auction with no bids notifies nobody. Skipped entirely
     * when notifications are disabled.
     */
    private function notifyClosedAuction(?array $closed): void
    {
        if ($closed === null || ! config('notifications.enabled')) {
            return;
        }

        $auction = $closed['auction'];
        $winnerId = $closed['winner_id'];

        if ($closed['reserve_not_met']) {
            $bidderIds = Bid::where('auction_id', $auction->id)
                ->whereNotNull('client_id')
                ->distinct()
                ->pluck('client_id');

            foreach ($bidderIds as $bidderId) {
                $bidder = Client::find($bidderId);

                if ($bidder) {
                    $bidder->notify(new ReserveNotMetNotification($auction));
                }
            }

            return;
        }

        if ($winnerId !== null) {
            $winner = Client::find($winnerId);

            if ($winner) {
                $winner->notify(new AuctionWonNotification(
                    $auction,
                    $closed['order_id'],
                    $closed['payment_deadline']
                ));
            }
        }

        $loserIds = Bid::where('auction_id', $auction->id)
            ->whereNotNull('client_id')
            ->distinct()
            ->pluck('client_id')
            ->reject(fn ($id) => (int) $id === (int) $winnerId);

        foreach ($loserIds as $loserId) {
            $loser = Client::find($loserId);

            if ($loser) {
                $loser->notify(new AuctionLostNotification($auction));
            }
        }
    }
}
