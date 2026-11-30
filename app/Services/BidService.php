<?php

namespace App\Services;

use App\Exceptions\BidException;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Notifications\OutbidNotification;
use App\Services\FraudDetectionService;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 - The single bid flow.
 *
 * This is the ONLY place that places an auction bid. It replaces the
 * old AuctionController::placeBid() inline logic, which read
 * current_price, compared it in PHP and save()d with no transaction
 * and no row lock, so two concurrent bids at the same price could
 * both pass and the last writer won silently.
 *
 * Safety comes from DB::transaction() + lockForUpdate(): the auction
 * row is locked, then the time window, status and price are re-checked
 * against the locked row, then the Bid row is created and
 * current_price is updated in the same transaction. A second
 * concurrent bid blocks on the lock, then sees the new current_price
 * and is rejected with 400 unless it is higher still.
 *
 * Rules enforced here (approved Phase 1 plan):
 * - only verified Clients may bid (callers must authenticate via the
 *   `site` guard; the service double-checks is_verified - and
 *   re-checks it on a freshly locked row inside the transaction,
 *   medium fixes M20);
 * - the amount must be strictly greater than the price in force
 *   (current_price, or starting_price if no bid has been placed);
 *   there is no fixed minimum increment. NULL prices count as 0
 *   (medium fixes M21);
 * - the auction must be 'active' and now() must be inside
 *   [start_time, end_time], where end_time is INCLUSIVE at second
 *   precision (medium fixes M5): a bid in the end second extends
 *   instead of being rejected when anti-sniping can still extend.
 *   Auctions with a NULL start_time are treated as already started;
 *   NULL end_time means no deadline (pre-existing data quality
 *   issue, see CHANGELOG-Phase-1).
 */
class BidService
{
    /**
     * High fixes (H6): outcome of the last placeBid() call, for
     * the broadcast. $lastAutoBidRounds is how many auto-bid
     * rounds ran (0 when none did); $lastFinalBid is the final
     * (highest) Bid row - the manual bid when no round ran, the
     * last auto-bid row otherwise. The controller broadcasts
     * BidPlaced with the FINAL bid, so bid_id/bid_amount always
     * match the final current_price.
     */
    public int $lastAutoBidRounds = 0;

    public ?Bid $lastFinalBid = null;

    /**
     * Place a bid and return the created Bid (fresh from the DB).
     *
     * @throws BidException with status 403 (ended / not started /
     *                      not verified) or 400 (amount not higher).
     */
    public function placeBid(Auction $auction, Client $client, float $amount): Bid
    {
        // Fast-path check on the passed object (a stale object is
        // caught again inside the transaction - see below).
        if (! $client->is_verified) {
            throw new BidException('Please verify your account first', 403);
        }

        $this->lastAutoBidRounds = 0;
        $this->lastFinalBid = null;

        // Wave 1 (E1): who is being outbid by this bid? Captured
        // INSIDE the transaction (the previous highest bid is read
        // against the locked auction row), but the notification is
        // dispatched only AFTER the transaction commits below - never
        // inside it, so a mail/queue failure can never roll the bid
        // back, and a rolled-back bid never notifies anyone.
        $previousBidderId = null;

        // Wave 2-A (H1): clients displaced by auto-bid rounds, and
        // the final highest bidder after all rounds. Filled inside
        // the transaction; notified on AFTER it commits (below).
        $displacedClientIds = [];
        $finalHighestClientId = $client->id;

        $bid = DB::transaction(function () use ($auction, $client, $amount, &$previousBidderId, &$displacedClientIds, &$finalHighestClientId) {
            // Lock the auction row so concurrent bids are serialised.
            $locked = Auction::where('id', $auction->id)->lockForUpdate()->firstOrFail();

            // Medium fixes (M20): the verification check used to
            // run only on the Client object the caller passed in -
            // a stale object (verified in memory, unverified in
            // the DB because an admin unverified them a second
            // ago) passed it. Re-load the client under a row lock
            // INSIDE the transaction and re-check there: this is
            // the authoritative check.
            $lockedClient = Client::where('id', $client->id)->lockForUpdate()->firstOrFail();

            if (! $lockedClient->is_verified) {
                throw new BidException('Please verify your account first', 403);
            }

            if ($locked->status !== 'active') {
                throw new BidException('This auction has ended', 403);
            }

            $now = now();

            if ($locked->start_time !== null && $now->lt($locked->start_time)) {
                throw new BidException('This auction has not started yet', 403);
            }

            // Medium fixes (M5): the end of the auction is decided
            // in SECONDS (signed whole seconds remaining), and the
            // end is INCLUSIVE at second precision.
            //   - secondsLeft < 0  (a full second or more past
            //     end_time): rejected, 'This auction has ended';
            //   - secondsLeft == 0 (inside the end second - from
            //     end_time up to just under one second after it):
            //     accepted ONLY when anti-sniping can still extend
            //     the deadline; otherwise the auction is over and
            //     cannot be extended, so the bid is rejected. A
            //     bidder hitting "bid" in the final second is not
            //     punished for clock skew, but there is no grace
            //     window beyond the end second;
            //   - secondsLeft > 0: accepted normally (and the
            //     anti-sniping block below may extend).
            //
            // Both sides are truncated to whole seconds first:
            // the DB stores end_time at second precision while
            // now() carries microseconds, and diffInSeconds()
            // returns a float - so a bid inside the end second
            // read as a small negative float (-0.12) and was
            // rejected, and a strict === 0 could never match a
            // float. Truncation makes the end second inclusive
            // exactly as documented above.
            $secondsLeft = null;

            if ($locked->end_time !== null) {
                $secondsLeft = (int) $now->copy()->startOfSecond()
                    ->diffInSeconds($locked->end_time->copy()->startOfSecond(), false);

                if ($secondsLeft < 0) {
                    throw new BidException('This auction has ended', 403);
                }

                if ($secondsLeft === 0) {
                    $canExtend = $locked->anti_sniping_enabled
                        && (int) $locked->extend_minutes > 0
                        && (int) $locked->total_extended_minutes < 30;

                    if (! $canExtend) {
                        throw new BidException('This auction has ended', 403);
                    }
                }
            }

            // Low fixes (L8): the price in force comes from the
            // model helper now (see Auction::effectivePrice) -
            // the M21 "NULL prices are 0" rule is the ?? 0 here.
            $floor = (float) ($locked->effectivePrice() ?? 0);

            if ($amount <= $floor) {
                throw new BidException('Your bid must be higher than the current price', 400);
            }

            // Wave 1 (E1): the previous highest bid, if any - its
            // owner is about to be outbid. Highest = max bid_value;
            // ties (possible only in legacy data, new bids must be
            // strictly greater) break by earliest bid, matching the
            // winner rule in CloseExpiredAuctions. Low fixes (L8):
            // the ordering lives in Auction::highestBidQuery now.
            $previousBid = $locked->highestBidQuery()->first();
            $previousBidderId = $previousBid ? $previousBid->client_id : null;

            // Server-side snapshot: never trust client-supplied product
            // data. Bidder identity comes from the authenticated Client.
            $firstImage = $locked->firstImage();

            $bid = Bid::create([
                'auction_id' => $locked->id,
                'client_id' => $client->id,
                'bid_value' => $amount,
                'name' => $client->name,
                'email' => $client->email,
                'phone' => null,
                'payment_method' => null,
                'product_title' => $locked->title,
                'product_image_url' => $firstImage,
                // Price in force BEFORE this bid (snapshot for the record).
                'product_price' => $floor,
                'is_read' => false,
            ]);

            $locked->current_price = $amount;

            // Wave 1 (H2) - anti-sniping, INSIDE the same transaction
            // and row lock as the bid itself.
            //
            // Medium fixes (M5): the window is compared in SECONDS
            // now. The old diffInMinutes() truncated: a bid 5m30s
            // before the end read as "5 minutes left" and extended
            // an auction whose window is 5 minutes, and a bid 4m59s
            // before the end read as 4. Seconds are exact.
            // The extension is PARTIAL when the 30-minute lifetime
            // cap has less than extend_minutes left: the deadline
            // moves out by whatever remainder is left
            // (min(extend_minutes, 30 - total_extended)), instead
            // of the old all-or-nothing rule that refused any
            // extension once the full amount no longer fit.
            if ($locked->anti_sniping_enabled
                && $locked->end_time !== null
                && (int) $locked->extend_minutes > 0
                && $secondsLeft !== null
            ) {
                $remainingCap = 30 - (int) $locked->total_extended_minutes;

                if ($secondsLeft >= 0
                    && $secondsLeft <= (int) $locked->extend_minutes * 60
                    && $remainingCap > 0
                ) {
                    $extension = min((int) $locked->extend_minutes, $remainingCap);
                    $locked->end_time = $locked->end_time->copy()->addMinutes($extension);
                    $locked->total_extended_minutes = (int) $locked->total_extended_minutes + $extension;
                }
            }

            $locked->save();

            // Wave 2-A (H1): auto-bidding, INSIDE the same
            // transaction and row lock as the manual bid. The
            // auto-bid rounds create their own Bid rows and move
            // current_price; the step applies ONLY to them - the
            // manual bid above already passed with no minimum
            // increment, and that rule is untouched.
            //
            // High fixes (H6): processAfterBid returns the rounds
            // and the final bid row, recorded here for the
            // broadcast (see the properties above).
            $autoBidResult = app(AutoBidService::class)
                ->processAfterBid($locked, (int) $client->id, $displacedClientIds);
            $finalHighestClientId = $autoBidResult['highest_client_id'];
            $this->lastAutoBidRounds = $autoBidResult['rounds'];
            // Null when no round ran - placeBid() fills it with the
            // fresh manual bid below.
            $this->lastFinalBid = $autoBidResult['final_bid'];

            // Wave Final (A6): fraud detection, INSIDE the same
            // transaction (so the velocity count includes this bid
            // and the flag's bid_id is set) but NEVER blocking:
            // the try/catch guarantees that a rule error - or a
            // flag insert failure - can never fail or roll back
            // the bid. A flag is only a note for admin review.
            try {
                app(FraudDetectionService::class)->checkBid($client, $locked, $amount, $bid->id);
            } catch (\Throwable $e) {
                // Deliberately swallowed: flagging must never
                // break bidding (see FraudDetectionService).
            }

            return $bid->fresh();
        });

        // High fixes (H6): no auto-bid round ran - the final bid
        // is the manual bid itself (fresh, so is_auto_bid is set).
        $this->lastFinalBid ??= $bid;

        // Wave 1 (E1) + Wave 2-A (H1): the bid is committed now.
        // Notify everyone who ended up displaced - the previous
        // highest bidder (outbid by the manual bid) plus every
        // client an auto-bid round displaced (including the manual
        // bidder, if an auto-bid outbid them) - deduplicated, and
        // never the final highest bidder (they may have been
        // displaced mid-round and then won back via their own
        // auto-bid), and only when notifications are enabled.
        if (config('notifications.enabled')) {
            $notifyIds = collect([$previousBidderId, ...$displacedClientIds])
                ->filter(fn ($id) => $id !== null)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->reject(fn ($id) => $id === (int) $finalHighestClientId);

            // Medium fixes (M7): the displaced clients are loaded
            // in ONE query and the fresh auction once - the old
            // loop did a Client::find AND an $auction->fresh() per
            // displaced client.
            $freshAuction = $auction->fresh();
            $displacedClients = Client::whereIn('id', $notifyIds->all())->get()->keyBy('id');

            foreach ($notifyIds as $notifyId) {
                $displaced = $displacedClients->get($notifyId);

                if ($displaced) {
                    // The amount shown is the final current price
                    // after all auto-bid rounds (with no auto-bids
                    // this is exactly the manual bid amount).
                    $displaced->notify(new OutbidNotification($freshAuction, (float) $freshAuction->current_price));
                }
            }
        }

        return $bid;
    }
}
