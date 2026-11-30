<?php

namespace App\Jobs;

use App\Http\Controllers\AnalyticsController;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\Order;
use App\Notifications\AuctionWonNotification;
use App\Services\FraudDetectionService;
use App\Services\OrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wave 2-A (E2) - Expire unpaid orders and offer the auction to
 * the runner-up.
 *
 * Runs from the scheduler every hour (see routes/console.php).
 * For each order still 'pending_payment' whose payment_deadline
 * has passed:
 *   - inside a transaction with a row lock on the order, re-check
 *     status and deadline, then mark it 'expired';
 *   - the runner-up is the highest bid on the same auction by a
 *     client who has NEVER had an expired order on this auction
 *     (Critical fix C3: excluding only the client whose order
 *     just expired let the offer ping-pong between the same two
 *     bidders forever - A expires -> B gets an order -> B expires
 *     -> A gets an order again...). Bids are ordered by amount
 *     desc, earliest first on ties;
 *   - if a runner-up exists: a fresh order is created for them
 *     (their bid amount, a new 24h deadline, commission recomputed
 *     from the current settings), the auction's winner_id moves to
 *     the runner-up, the auction stays 'awaiting_payment', and the
 *     runner-up is notified with the new order data (after the
 *     transaction commits);
 *   - if there is no runner-up: the auction goes back to 'ended'.
 *     The winner_id STAYS the original winner (documented
 *     decision: the field records who won the auction, even though
 *     they never paid - the order row itself records the expiry).
 *
 * The original winner is NOT notified again on expiry: they
 * already received the "won" notification with the deadline when
 * the auction closed. The job is idempotent: re-running it only
 * touches orders that are still 'pending_payment'.
 */
class ExpireUnpaidOrders implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(): void
    {
        Order::where('status', 'pending_payment')
            ->where('payment_deadline', '<=', now())
            ->chunkById(100, function ($orders) {
                foreach ($orders as $order) {
                    $expired = null;

                    DB::transaction(function () use ($order, &$expired) {
                        $locked = Order::where('id', $order->id)->lockForUpdate()->first();

                        if (! $locked || $locked->status !== 'pending_payment') {
                            return;
                        }

                        // Re-check after acquiring the lock.
                        if ($locked->payment_deadline !== null && $locked->payment_deadline->isFuture()) {
                            return;
                        }

                        $locked->status = 'expired';
                        // Medium fixes (M16): stamp when it expired.
                        $locked->expired_at = now();
                        $locked->save();

                        // Wave Final (A6) rule 4: repeated payment
                        // failure. When an order expires, flag the
                        // client if they now have 2+ expired orders.
                        // Flag-only, and wrapped in try/catch so a
                        // flagging error can never break the expiry
                        // (same rule as the BidService call site).
                        try {
                            $expiredClient = $locked->client_id !== null
                                ? Client::find($locked->client_id)
                                : null;

                            if ($expiredClient) {
                                app(FraudDetectionService::class)->checkRepeatedPaymentFailure(
                                    $expiredClient,
                                    $locked->auction_id,
                                    $locked->id
                                );
                            }
                        } catch (\Throwable $e) {
                            // Deliberately swallowed (see above).
                        }

                        $auction = Auction::where('id', $locked->auction_id)->lockForUpdate()->first();

                        if (! $auction) {
                            return;
                        }

                        // Runner-up: highest bid by a client who
                        // has never had an expired order on this
                        // auction. Ties break by earliest bid,
                        // matching the winner rule in
                        // CloseExpiredAuctions.
                        //
                        // Critical fix C3: the old query excluded
                        // only the client whose order just expired
                        // ('!=', $locked->client_id). After the
                        // runner-up's order expired too, the
                        // original winner was the highest remaining
                        // bid again, so the offer ping-ponged
                        // between the same two bidders forever and
                        // the auction never reached 'ended'. The
                        // whereNotIn() below excludes EVERY client
                        // with an expired order on this auction, so
                        // each bidder gets exactly one chance.
                        // Low fixes (L8): the highest-bid ordering
                        // lives in Auction::highestBidQuery now.
                        $runnerUpBid = $auction->highestBidQuery()
                            ->whereNotNull('client_id')
                            ->where('client_id', '!=', $locked->client_id)
                            ->whereNotIn('client_id', function ($query) use ($auction) {
                                $query->select('client_id')->from('orders')
                                    ->where('auction_id', $auction->id)
                                    ->where('status', 'expired');
                            })
                            ->first();

                        // High fixes (H5): the runner-up must meet
                        // the reserve price too. CloseExpiredAuctions
                        // never sells below reserve - but this job
                        // used to offer the auction to a runner-up
                        // whose bid was under it (e.g. reserve
                        // 1000, winner 1100 unpaid, runner-up 900
                        // would have bought for 900). Below reserve
                        // the runner-up is treated as no runner-up:
                        // the auction ends with no winner and no
                        // order.
                        if ($runnerUpBid !== null
                            && $auction->reserve_price !== null
                            && (float) $runnerUpBid->bid_value < (float) $auction->reserve_price
                        ) {
                            $runnerUpBid = null;
                        }

                        if (! $runnerUpBid) {
                            // Nobody else bid: the auction ends with
                            // no payable winner. winner_id stays the
                            // original winner (see class docblock).
                            $auction->status = 'ended';
                            $auction->save();

                            $expired = [
                                'auction' => $auction->fresh(),
                                'runner_up_id' => null,
                                'order_id' => null,
                                'payment_deadline' => null,
                            ];

                            return;
                        }

                        $runnerUp = Client::findOrFail($runnerUpBid->client_id);

                        // Medium fixes (M3): the runner-up order
                        // reuses the ORIGINAL order's commission
                        // percents, not the live settings - a
                        // commission change between the close and
                        // this expiry must not rewrite what the
                        // runner-up pays. NULL percents (a pre-M3
                        // original order) fall back to the live
                        // settings inside createOrderForWinner.
                        $newOrder = app(OrderService::class)->createOrderForWinner(
                            $auction,
                            $runnerUp,
                            (float) $runnerUpBid->bid_value,
                            [
                                'total' => $locked->commission_total_percent,
                                'buyer' => $locked->commission_buyer_percent,
                                'seller' => $locked->commission_seller_percent,
                            ]
                        );

                        $auction->winner_id = $runnerUp->id;
                        $auction->status = 'awaiting_payment';
                        $auction->save();

                        $expired = [
                            'auction' => $auction->fresh(),
                            'runner_up_id' => $runnerUp->id,
                            'order_id' => $newOrder->id,
                            'payment_deadline' => $newOrder->payment_deadline->toDateTimeString(),
                        ];
                    });

                    $this->notifyRunnerUp($expired);

                    // Medium fixes (M19): an expiry changes the
                    // analytics numbers (pending -> expired, and a
                    // runner-up order may be created) - forget the
                    // cached overview so the next call recomputes.
                    // $expired is null when the order was already
                    // handled by another run, so nothing is
                    // forgotten then.
                    if ($expired !== null) {
                        Cache::forget(AnalyticsController::CACHE_KEY);
                    }
                }
            });
    }

    /**
     * Notify the runner-up AFTER the expiry transaction committed
     * (never inside it). Nothing is sent when there is no
     * runner-up, and nothing extra is sent to the expired winner.
     * Skipped entirely when notifications are disabled.
     */
    private function notifyRunnerUp(?array $expired): void
    {
        if ($expired === null
            || $expired['runner_up_id'] === null
            || ! config('notifications.enabled')
        ) {
            return;
        }

        $runnerUp = Client::find($expired['runner_up_id']);

        if ($runnerUp) {
            $runnerUp->notify(new AuctionWonNotification(
                $expired['auction'],
                $expired['order_id'],
                $expired['payment_deadline']
            ));
        }
    }
}
