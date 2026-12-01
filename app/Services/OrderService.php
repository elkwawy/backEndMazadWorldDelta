<?php

namespace App\Services;

use App\Http\Controllers\AnalyticsController;
use App\Models\Auction;
use App\Models\Client;
use App\Models\Order;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wave 2-A (E2 + H4): winner checkout (manual payment).
 *
 * createOrderForWinner() is called from CloseExpiredAuctions (and
 * from ExpireUnpaidOrders for the runner-up) INSIDE the caller's
 * transaction, so it does NOT open its own transaction - it only
 * creates the row. The commission is computed here, at creation
 * time, from the platform settings (H4): total 5% by default,
 * split 2.5% buyer / 2.5% seller. The seller share is RECORDED on
 * the order, but since the seller today is the admin (no seller
 * accounts until Wave 3), its actual collection is manual /
 * administrative - there is no seller payout flow yet.
 *
 * markPaid() / cancel() are standalone transitions: they lock the
 * order row with lockForUpdate inside their own transaction and
 * re-check the status, so two admins racing to mark-paid/cancel
 * the same order cannot both succeed. They return false (instead
 * of throwing) when the order is not pending_payment, so the
 * controller can answer 409.
 */
class OrderService
{
    /**
     * Payment deadline for a new order: 24 hours from creation
     * (user decision, 2026-11-25 - first picked 48h, then changed
     * to 24h).
     */
    public const PAYMENT_DEADLINE_HOURS = 24;

    /**
     * Create the pending-payment order for a winner. Must be called
     * inside the caller's transaction (CloseExpiredAuctions /
     * ExpireUnpaidOrders). No transaction is opened here.
     *
     * Medium fixes (M3): the commission percents used are stored
     * ON the order. A runner-up order passes the ORIGINAL order's
     * percents ($percents) so a commission change between the
     * close and the expiry cannot rewrite what the runner-up
     * pays; a fresh winner order passes null and reads the live
     * settings. NULL percents on an old (pre-M3) original order
     * fall back to the live settings as well.
     */
    public function createOrderForWinner(Auction $auction, Client $winner, float $amount, ?array $percents = null): Order
    {
        $commission = $this->commissionFor($amount, $percents);

        return Order::create([
            'auction_id' => $auction->id,
            'client_id' => $winner->id,
            'amount' => $amount,
            'commission_total' => $commission['total'],
            'commission_buyer' => $commission['buyer'],
            'commission_seller' => $commission['seller'],
            'commission_total_percent' => $commission['total_percent'],
            'commission_buyer_percent' => $commission['buyer_percent'],
            'commission_seller_percent' => $commission['seller_percent'],
            'status' => 'pending_payment',
            'payment_deadline' => now()->addHours(self::PAYMENT_DEADLINE_HOURS),
            'proof_submitted' => false,
        ]);
    }

    /**
     * Commission math (H4): each share is rounded to 2 decimals
     * from the configured percent. Example: amount 10000 at the
     * 5% / 2.5% / 2.5% defaults -> total 500, buyer 250, seller 250.
     *
     * Medium fixes (M2): the rounding is exact - buyer is rounded
     * first, then seller = total - buyer, so buyer + seller =
     * total to the cent. The old code rounded all three
     * independently, so e.g. amount 333.33 at 5% / 2.5% / 2.5%
     * gave total 16.67, buyer 8.33, seller 8.33 (sum 16.66, one
     * cent short of the total). $percents overrides the live
     * settings (M3, runner-up orders).
     */
    public function commissionFor(float $amount, ?array $percents = null): array
    {
        $totalPercent = (float) ($percents['total'] ?? PlatformSetting::get('commission_total_percent', '5'));
        $buyerPercent = (float) ($percents['buyer'] ?? PlatformSetting::get('commission_buyer_percent', '2.5'));
        $sellerPercent = (float) ($percents['seller'] ?? PlatformSetting::get('commission_seller_percent', '2.5'));

        $total = round($amount * $totalPercent / 100, 2);
        $buyer = round($amount * $buyerPercent / 100, 2);

        return [
            'total' => $total,
            'buyer' => $buyer,
            // M2: the remainder, so buyer + seller == total exactly.
            'seller' => round($total - $buyer, 2),
            'total_percent' => $totalPercent,
            'buyer_percent' => $buyerPercent,
            'seller_percent' => $sellerPercent,
        ];
    }

    /**
     * Mark a pending order as paid (admin confirmed the manual
     * payment). Also completes the auction. False when the order
     * is not pending_payment (already paid / cancelled / expired).
     *
     * Medium fixes (M4): an order whose payment_deadline has
     * passed is ALSO refused, even if ExpireUnpaidOrders has not
     * swept it yet - marking it paid after the deadline would
     * resurrect an order the runner-up may already have been
     * offered. (The caller maps false to 409.)
     *
     * Medium fixes (M19): the analytics overview is cached, and
     * a payment changes its revenue numbers - the cache key is
     * forgotten here so the next overview recomputes. The manual
     * refresh endpoint still exists as well.
     */
    public function markPaid(Order $order): bool
    {
        $paid = DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending_payment') {
                return false;
            }

            // Medium fixes (M4): refuse after the deadline.
            if ($locked->payment_deadline !== null && $locked->payment_deadline->isPast()) {
                return false;
            }

            $locked->status = 'paid';
            $locked->paid_at = now();
            $locked->save();

            $auction = Auction::where('id', $locked->auction_id)->lockForUpdate()->first();

            if ($auction) {
                $auction->status = 'completed';
                $auction->save();
            }

            return true;
        });

        if ($paid) {
            Cache::forget(AnalyticsController::CACHE_KEY);
        }

        return $paid;
    }

    /**
     * Cancel a pending order (admin). The auction goes back to
     * 'ended' so it can be re-listed or handled manually; the
     * winner_id stays as it was (the client who won but did not
     * pay). False when the order is not pending_payment.
     */
    public function cancel(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::where('id', $order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending_payment') {
                return false;
            }

            // QA mandate (2026-11-30) — M2: refuse after the
            // deadline, mirroring markPaid's M4 guard. An overdue
            // order belongs to the expiry job (runner-up offer);
            // letting an admin cancel it bypasses the runner-up
            // fallback and ends the auction with no offer made.
            if ($locked->payment_deadline !== null && $locked->payment_deadline->isPast()) {
                return false;
            }

            $locked->status = 'cancelled';
            $locked->cancelled_at = now();
            $locked->save();

            $auction = Auction::where('id', $locked->auction_id)->lockForUpdate()->first();

            if ($auction) {
                $auction->status = 'ended';
                $auction->save();
            }

            return true;
        });
    }
}
