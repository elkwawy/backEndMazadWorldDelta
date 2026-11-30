<?php

namespace App\Services;

use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Models\FraudFlag;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Seller;

/**
 * Wave Final (A6): rule-based fraud detection - flags only,
 * NEVER blocking.
 *
 * Every method here only CREATES FraudFlag rows for an admin to
 * review. No method throws for a rule hit, no method returns a
 * "block" decision, and no caller is allowed to let a flag change
 * the outcome of a bid or an order expiry: both call sites
 * (BidService::placeBid and ExpireUnpaidOrders::handle) wrap the
 * call in try/catch, so even a bug in a rule can never break
 * bidding or expiry. A flagging failure is silently swallowed by
 * design - the transaction it runs in is more important than the
 * flag (the alternative, failing the bid, would let a fraud rule
 * deny service to legitimate bidders).
 *
 * Rules (all flag-only):
 *   1. bid_velocity - a client placed more than 10 bids in the
 *      last 5 minutes (bot-like speed);
 *   2. new_account_large_bid - the client account is less than
 *      24 hours old and the bid is over 5000;
 *   3. self_bidding - the bidding client is ALSO a seller (matched
 *      by email) and the auction belongs to that seller (shill
 *      bidding to inflate their own price);
 *   4. repeated_payment_failure - the client has 2 or more expired
 *      (unpaid) orders (checked from ExpireUnpaidOrders when an
 *      order expires; an already-open flag for the same client is
 *      not duplicated).
 *
 * Medium fixes (M6):
 *   - the thresholds (10 / 5 min / 24h / 5000) live in
 *     platform_settings now (seeded by migration 000029), with
 *     the same values as defaults - an admin can tune them
 *     without a deploy;
 *   - rules 1-3 dedupe like rule 4 already did: an already-open
 *     flag for the same client+rule is not duplicated (the admin
 *     already has the case open);
 *   - the velocity count excludes AUTO-BID rows (is_auto_bid):
 *     auto-bid rounds are system reactions to a manual bid, not
 *     bot behaviour - counting them flagged every proxy bidder
 *     as a bot. Auto-bid rounds never pass through checkBid()
 *     themselves (only the manual bid that triggers them is
 *     checked);
 *   - the self-bidding email comparison is normalised
 *     (lowercase, trimmed) on both sides, so 'User@X.com' and
 *     'user@x.com' match.
 */
class FraudDetectionService
{
    /**
     * Check one placed bid against rules 1-3 and flag every rule
     * it trips (a bid may trip several rules at once).
     *
     * Called from BidService AFTER the bid row is created, still
     * inside the bid transaction - so $bidId and the velocity count
     * include the bid that just happened.
     */
    public function checkBid(Client $client, Auction $auction, float $amount, ?int $bidId = null): void
    {
        // Rule 1: bid velocity - more than N manual bids in the
        // last M minutes. The count includes the bid just placed,
        // but NOT auto-bid rows (M6 - see the class docblock).
        $velocityThreshold = (int) PlatformSetting::get('fraud_velocity_threshold', '10');
        $velocityWindowMinutes = (int) PlatformSetting::get('fraud_velocity_window_minutes', '5');

        $recentBids = Bid::where('client_id', $client->id)
            ->where('is_auto_bid', false)
            ->where('created_at', '>=', now()->subMinutes($velocityWindowMinutes))
            ->count();

        if ($recentBids > $velocityThreshold) {
            $this->createFlagIfNew([
                'client_id' => $client->id,
                'auction_id' => $auction->id,
                'bid_id' => $bidId,
                'rule' => 'bid_velocity',
                'details' => [
                    'bids_in_last_'.$velocityWindowMinutes.'_minutes' => $recentBids,
                    'threshold' => $velocityThreshold,
                ],
            ]);
        }

        // Rule 2: new account + large amount - an account created
        // less than H hours ago bidding over T.
        $newAccountAgeHours = (int) PlatformSetting::get('fraud_new_account_age_hours', '24');
        $newAccountAmount = (float) PlatformSetting::get('fraud_new_account_amount', '5000');

        if ($client->created_at !== null
            && $client->created_at->gte(now()->subHours($newAccountAgeHours))
            && $amount > $newAccountAmount
        ) {
            $this->createFlagIfNew([
                'client_id' => $client->id,
                'auction_id' => $auction->id,
                'bid_id' => $bidId,
                'rule' => 'new_account_large_bid',
                'details' => [
                    'amount' => $amount,
                    'threshold' => $newAccountAmount,
                    'account_created_at' => $client->created_at->toDateTimeString(),
                ],
            ]);
        }

        // Rule 3: self-bidding - the client is also a seller (same
        // email, normalised - M6) and this auction is theirs.
        // Sellers bidding on their own auctions inflate the price;
        // the bid itself still stands (flag-only), the admin
        // decides what to do.
        $seller = Seller::whereRaw(
            'LOWER(TRIM(email)) = ?',
            [strtolower(trim((string) $client->email))]
        )->first();

        if ($seller !== null
            && $auction->seller_id !== null
            && (int) $auction->seller_id === (int) $seller->id
        ) {
            $this->createFlagIfNew([
                'client_id' => $client->id,
                'seller_id' => $seller->id,
                'auction_id' => $auction->id,
                'bid_id' => $bidId,
                'rule' => 'self_bidding',
                'details' => [
                    'amount' => $amount,
                ],
            ]);
        }
    }

    /**
     * Rule 4: repeated payment failure. Called from
     * ExpireUnpaidOrders when one of the client's orders expires.
     * Flags when the client now has 2 or more expired orders.
     * An already-open flag for the same client is NOT duplicated:
     * the admin already has the case open, a second row adds
     * nothing but noise.
     */
    public function checkRepeatedPaymentFailure(Client $client, ?int $auctionId = null, ?int $orderId = null): void
    {
        $expiredCount = Order::where('client_id', $client->id)
            ->where('status', 'expired')
            ->count();

        if ($expiredCount < 2) {
            return;
        }

        $this->createFlagIfNew([
            'client_id' => $client->id,
            'auction_id' => $auctionId,
            'rule' => 'repeated_payment_failure',
            'details' => [
                'expired_orders_count' => $expiredCount,
                'threshold' => 2,
                'latest_expired_order_id' => $orderId,
            ],
        ]);
    }

    /**
     * Medium fixes (M6): create the flag ONLY when no OPEN flag
     * for the same client+rule exists yet - the dedupe rule 4
     * already had, now shared by rules 1-3 as well. The check is
     * per client+rule (not per auction): one open case per rule
     * per client is enough for an admin to act on, and a second
     * row adds nothing but noise.
     */
    private function createFlagIfNew(array $attributes): void
    {
        $alreadyOpen = FraudFlag::where('client_id', $attributes['client_id'])
            ->where('rule', $attributes['rule'])
            ->where('status', 'open')
            ->exists();

        if ($alreadyOpen) {
            return;
        }

        $this->createFlag($attributes);
    }

    private function createFlag(array $attributes): void
    {
        FraudFlag::create(array_merge(['status' => 'open'], $attributes));
    }
}
