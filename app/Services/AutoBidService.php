<?php

namespace App\Services;

use App\Models\Auction;
use App\Models\AutoBid;
use App\Models\Bid;
use App\Models\Client;
use App\Models\PlatformSetting;

/**
 * Wave 2-A (H1): auto-bidding (proxy bidding).
 *
 * The increment tiers come from platform_settings (H4) and are
 * read on every call, so an admin tier change applies immediately
 * without a deploy. Defaults (approved 2026-11-25):
 *   price < 1000      -> step 10
 *   price 1000-9999   -> step 50
 *   price 10000+      -> step 100
 *
 * processAfterBid() is called from BidService INSIDE the bid
 * transaction, while the auction row is already locked. It loops
 * (max 50 rounds) while some OTHER client's active auto-bid can
 * still cover current_price + step: the auto-bid with the highest
 * max_amount (ties: earliest created) bids min(current + step,
 * its max). Each auto-bid round creates a real Bid row (same
 * fields BidService sets for a manual bid) and updates
 * current_price, and the client it displaced is collected in
 * $displacedClientIds so BidService can notify them AFTER the
 * transaction commits.
 *
 * The step applies ONLY to auto-bids. Manual bids still have NO
 * minimum increment (Phase 1 rule, unchanged): a manual bid of
 * current_price + 1 always works.
 */
class AutoBidService
{
    /**
     * Medium fixes (M7): the tiers are read from platform_settings
     * ONCE per service instance (one DB read per bid request) and
     * then cached - the old code re-read them on every auto-bid
     * round (up to 50 reads per manual bid). The service is
     * resolved per request (app(AutoBidService::class)), so the
     * cache never outlives the request and a tier change still
     * applies to the next bid.
     *
     * @var array|null
     */
    private ?array $tiersCache = null;

    /**
     * The increment step for a given current price, from the
     * configured tiers. Falls back to the approved defaults when
     * the setting is missing or malformed.
     */
    public function stepFor(float $price): float
    {
        foreach ($this->tiers() as $tier) {
            $max = $tier['max'] ?? null;

            if ($max === null || $price <= (float) $max) {
                return (float) ($tier['step'] ?? 10);
            }
        }

        return 100.0;
    }

    /**
     * The configured tiers, or the approved defaults when the
     * setting is missing, invalid JSON, or has a malformed entry.
     */
    public function tiers(): array
    {
        if ($this->tiersCache !== null) {
            return $this->tiersCache;
        }

        $defaults = [
            ['max' => 999.99, 'step' => 10],
            ['max' => 9999.99, 'step' => 50],
            ['max' => null, 'step' => 100],
        ];

        $raw = PlatformSetting::get('auto_bid_tiers');

        if (! is_string($raw) || $raw === '') {
            return $this->tiersCache = $defaults;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || $decoded === []) {
            return $this->tiersCache = $defaults;
        }

        foreach ($decoded as $tier) {
            if (! is_array($tier)
                || ! isset($tier['step'])
                || ! is_numeric($tier['step'])
                || (float) $tier['step'] < 1
                || (! array_key_exists('max', $tier))
                || ($tier['max'] !== null && ! is_numeric($tier['max']))
            ) {
                return $this->tiersCache = $defaults;
            }
        }

        return $this->tiersCache = array_values($decoded);
    }

    /**
     * Run the auto-bid rounds after a manual bid was created.
     * Called INSIDE BidService's transaction with the auction row
     * locked; $auction is the locked instance and is mutated in
     * place (current_price updated and saved each round).
     *
     * @param  array<int>  $displacedClientIds  filled with the ids
     *         of clients displaced by auto-bids (the manual bidder
     *         included, if an auto-bid outbid them).
     * @return array{highest_client_id: int, rounds: int, final_bid: ?Bid}
     *         the client id of the final highest bidder, how many
     *         auto-bid rounds ran, and the final (highest) Bid row
     *         - the manual bid when no round ran. BidService needs
     *         the final bid so the broadcast BidPlaced event always
     *         carries bid_id/bid_amount matching current_price
     *         (High fixes H6).
     */
    public function processAfterBid(Auction $auction, int $currentHighestClientId, array &$displacedClientIds): array
    {
        $highestClientId = $currentHighestClientId;
        $rounds = 0;
        $finalBid = null;

        // Medium fixes (M22): clients whose row is gone mid-loop
        // are skipped (see below) and must not be picked again on
        // the next round, or the loop would spin on the same dead
        // candidate until the 50-round cap.
        $skippedClientIds = [];

        for ($round = 0; $round < 50; $round++) {
            // Low fixes (L8): the price in force comes from the
            // model helper now (M21 "NULL prices are 0" is the
            // ?? 0 here).
            $currentPrice = (float) ($auction->effectivePrice() ?? 0);
            $step = $this->stepFor($currentPrice);

            // The strongest auto-bid that can still cover one more
            // step above the current price, excluding the client who
            // is currently highest. Highest max wins; ties break by
            // earliest auto-bid (created_at, then id).
            //
            // High fixes (H4): unverified clients are excluded
            // here too (defense in depth - a client may have
            // un-verified after setting the auto-bid, or set it
            // before the store() check existed). The join keeps it
            // one query; created_at/id are qualified because both
            // tables have them.
            $candidateQuery = AutoBid::where('auto_bids.auction_id', $auction->id)
                ->where('auto_bids.is_active', true)
                ->where('auto_bids.client_id', '!=', $highestClientId)
                ->where('auto_bids.max_amount', '>=', $currentPrice + $step)
                ->join('clients', 'clients.id', '=', 'auto_bids.client_id')
                ->where('clients.is_verified', true)
                ->orderByDesc('auto_bids.max_amount')
                ->orderBy('auto_bids.created_at')
                ->orderBy('auto_bids.id')
                ->select('auto_bids.*');

            if ($skippedClientIds !== []) {
                $candidateQuery->whereNotIn('auto_bids.client_id', $skippedClientIds);
            }

            $candidate = $candidateQuery->first();

            if (! $candidate) {
                break;
            }

            $newAmount = min($currentPrice + $step, (float) $candidate->max_amount);

            if ($newAmount <= $currentPrice) {
                break;
            }

            $candidateClient = Client::find($candidate->client_id);

            // Medium fixes (M22): a deleted client mid-loop used
            // to `break` the whole auto-bid run - every other
            // auto-bidder after them never got a chance. `continue`
            // skips just that candidate (and records them, so the
            // next round picks the next strongest auto-bid instead
            // of the same dead one).
            if (! $candidateClient) {
                $skippedClientIds[] = (int) $candidate->client_id;

                continue;
            }

            $finalBid = $this->createAutoBidRow($auction, $candidateClient, $newAmount, $currentPrice);
            $rounds++;

            $displacedClientIds[] = $highestClientId;

            $auction->current_price = $newAmount;
            $auction->save();

            $highestClientId = (int) $candidate->client_id;
        }

        return [
            'highest_client_id' => $highestClientId,
            'rounds' => $rounds,
            'final_bid' => $finalBid,
        ];
    }

    /**
     * One Bid row for an auto-bid round - the same fields
     * BidService sets for a manual bid (bidder identity from the
     * Client, product snapshot from the auction, price in force
     * BEFORE this bid). No anti-sniping extension here: the
     * extension, if any, was already decided by the manual bid
     * that triggered this round. (Medium fixes, M22: this is a
     * deliberate decision, not an oversight - auto-bid rounds are
     * system reactions to a manual bid, not new bids in their own
     * right, so they never extend the deadline on their own.)
     */
    private function createAutoBidRow(Auction $auction, Client $client, float $amount, float $floor): Bid
    {
        $firstImage = $auction->firstImage();

        return Bid::create([
            'auction_id' => $auction->id,
            'client_id' => $client->id,
            // High fixes (H6): mark the row so the admin list, the
            // API and the fraud rules can tell auto-bid rows apart
            // from manual bids.
            'is_auto_bid' => true,
            'bid_value' => $amount,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => null,
            'payment_method' => null,
            'product_title' => $auction->title,
            'product_image_url' => $firstImage,
            'product_price' => $floor,
            'is_read' => false,
        ]);
    }
}
