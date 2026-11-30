<?php

namespace App\Http\Resources;

use App\Models\Bid;
use App\Models\Order;
use App\Support\UploadDisk;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of a Bid.
 * Relations are included only when the controller loaded them.
 *
 * Wave 1 (E3): 'status' is included ONLY when the auction relation
 * is loaded (it is meaningless without the auction's winner and
 * current price). The rule, in order:
 *   - 'won'     : the auction's winner_id is this bid's client
 *                 AND the sale completed (status 'completed', or
 *                 a paid order exists for this client) - High
 *                 fixes (H7): being the winner while the order
 *                 is still unpaid is NOT a win yet.
 *   - 'awaiting_payment' : the winner, while the order is still
 *                 unpaid (H7).
 *   - 'lost'    : the auction closed (ended, awaiting_payment or
 *                 completed) and the winner is someone else - or
 *                 the winner never completed the sale (ended
 *                 without a paid order).
 *   - 'leading' : this bid is the auction's highest bid - its amount
 *                 equals the auction's current_price AND it is the
 *                 latest bid placed at that amount (created_at desc,
 *                 id desc). In normal flow amounts are unique per
 *                 auction (bids must be strictly greater), so the
 *                 "latest at that amount" is simply the only bid at
 *                 that amount; the tiebreak only matters for legacy
 *                 data with equal amounts.
 *   - 'outbid'  : anything else (a higher bid exists).
 *
 * Medium fixes (M7): the status used to cost up to two queries
 * PER bid (one paid-order EXISTS, one "latest at amount" lookup).
 * Both now come from data the controller preloads for the whole
 * page (see ClientBidController::myBids): the auction's paid
 * orders (relation 'orders') and the latest bid id per
 * (auction, amount) (attribute 'latest_bid_id_at_amount'). The
 * queries below are only the fallback for a caller that did not
 * preload - the behaviour is identical either way.
 */
class BidResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'auction_id' => $this->auction_id,
            'client_id' => $this->client_id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'bid_value' => $this->bid_value,
            'payment_method' => $this->payment_method,
            'product_title' => $this->product_title,
            // Round 3: the snapshot is a stored path on the public
            // disk (BidService/AutoBidService copy the auction's
            // firstImage()); return its public URL like every other
            // image field, so the dashboard <img> resolves it
            // instead of 404ing against the dashboard origin.
            'product_image_url' => UploadDisk::url($this->product_image_url),
            'product_price' => $this->product_price,
            'is_read' => $this->is_read,
            // High fixes (H6): auto-bid rows are marked (see
            // AutoBidService) so the admin list and the API can
            // tell them apart from manual bids.
            'is_auto_bid' => (bool) $this->is_auto_bid,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('auction') && $this->auction) {
            $data['auction'] = (new AuctionResource($this->auction))->toArray($request);
        }

        if ($this->relationLoaded('client') && $this->client) {
            $data['client'] = (new ClientResource($this->client))->toArray($request);
        }

        // Wave 1 (E3): per-bid status, only when the auction is loaded.
        if ($this->relationLoaded('auction') && $this->auction) {
            $data['status'] = $this->status();
        }

        return $data;
    }

    private function status(): string
    {
        $auction = $this->auction;

        $isWinner = $auction->winner_id !== null
            && (int) $auction->winner_id === (int) $this->client_id;

        if ($isWinner) {
            // High fixes (H7): 'won' means the sale actually
            // completed - the auction is 'completed' (admin
            // confirmed the payment) or a paid order exists for
            // this client on this auction. Merely being the
            // winner while the order is still unpaid
            // ('awaiting_payment') is NOT a win yet: the winner
            // may never pay.
            if ($auction->status === 'completed') {
                return 'won';
            }

            // Medium fixes (M7): use the preloaded paid orders
            // when the controller loaded them (myBids loads the
            // auction's paid orders for the whole page); fall back
            // to the single EXISTS query otherwise.
            if ($auction->relationLoaded('orders')) {
                $paid = $auction->orders->contains(
                    fn ($order) => (int) $order->client_id === (int) $this->client_id
                );
            } else {
                $paid = Order::where('auction_id', $auction->id)
                    ->where('client_id', $this->client_id)
                    ->where('status', 'paid')
                    ->exists();
            }

            if ($paid) {
                return 'won';
            }

            if ($auction->status === 'awaiting_payment') {
                return 'awaiting_payment';
            }

            // The auction ended without a completed sale (e.g.
            // the order expired with no runner-up): the win
            // never materialised, so the bid counts as lost.
            return 'lost';
        }

        // Test fixes: a closed auction is 'lost' for everyone but the
        // winner - and a closed auction is not only 'ended'. Since
        // Wave 2-A a close with a winner parks the auction in
        // 'awaiting_payment' (and later 'completed'), so checking
        // only 'ended' mislabelled every loser of a won auction as
        // 'outbid'.
        if (in_array($auction->status, ['ended', 'awaiting_payment', 'completed'], true)) {
            return 'lost';
        }

        // Medium fixes (M7): use the preloaded latest-bid id for
        // this (auction, amount) when the controller set it (see
        // ClientBidController::myBids - one query for the whole
        // page, MAX(id) per pair; ids grow with creation time, so
        // MAX(id) IS the latest bid at that amount). Fall back to
        // the single query otherwise.
        if (array_key_exists('latest_bid_id_at_amount', $this->resource->getAttributes())) {
            $latestBidId = $this->resource->getAttributes()['latest_bid_id_at_amount'];
        } else {
            $latestAtAmount = Bid::where('auction_id', $auction->id)
                ->where('bid_value', $this->bid_value)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $latestBidId = $latestAtAmount?->id;
        }

        $isHighest = $latestBidId !== null
            && (int) $latestBidId === (int) $this->id
            && $auction->current_price !== null
            && (float) $this->bid_value === (float) $auction->current_price;

        return $isHighest ? 'leading' : 'outbid';
    }
}
