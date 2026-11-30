<?php

namespace App\Http\Resources;

use App\Models\Client;
use App\Models\Watchlist;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of an Auction.
 * 'images' is the accessor output (array of public URLs) as-is.
 * Relations are included only when the controller loaded them
 * (whenLoaded checks are done explicitly so the shape does not
 * depend on JsonResource's MissingValue filtering).
 *
 * Wave 1 (E4): 'is_watched' is included only when a Client is
 * authenticated via the site guard - it is a per-client fact, so
 * public/admin responses do not carry it.
 *
 * Medium fixes (M7): the per-auction EXISTS query is GONE. The
 * controllers load the flag for the whole page at once
 * (withExists in listQuery / WatchlistController::index), and the
 * resource reads the preloaded attribute. The single-query
 * fallback below exists only for callers that did not preload
 * (e.g. showSingleAuction without a site client is never
 * affected - it has no site client at all - and any future
 * single-auction endpoint that forgets the preload).
 */
class AuctionResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'images' => $this->images,
            'starting_price' => $this->starting_price,
            'current_price' => $this->current_price,
            'category_id' => $this->category_id,
            'paymentLink' => $this->paymentLink,
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'status' => $this->status,
            'winner_id' => $this->winner_id,
            // Wave Final (H5): the seller who listed the auction
            // (NULL = admin-created auction).
            'seller_id' => $this->seller_id,
            // Wave Final (A5): scheduled publish time (NULL unless
            // the auction is/was scheduled).
            'published_at' => $this->published_at,
            // Wave 2-A (E6): whether the reserve price is met.
            // TRUE when there is no reserve (reserve_price NULL) or
            // the current price reached it. The reserve_price VALUE
            // itself is NEVER exposed in any response.
            'reserve_met' => $this->reserve_price === null
                || ($this->current_price !== null && (float) $this->current_price >= (float) $this->reserve_price),
            // Wave 1 (H2): anti-sniping settings.
            'anti_sniping_enabled' => $this->anti_sniping_enabled,
            'extend_minutes' => $this->extend_minutes,
            'total_extended_minutes' => $this->total_extended_minutes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('category') && $this->category) {
            $data['category'] = (new CategoryResource($this->category))->toArray($request);
        }

        if ($this->relationLoaded('winner') && $this->winner) {
            $data['winner'] = (new ClientResource($this->winner))->toArray($request);
        }

        // Wave Final (H5): the seller who listed the auction, only
        // when the controller loaded it. Only id, name and
        // business_name are ever exposed - NEVER the seller's email
        // or password (they are also in Seller::$hidden).
        if ($this->relationLoaded('seller') && $this->seller) {
            $data['seller'] = [
                'id' => $this->seller->id,
                'name' => $this->seller->name,
                'business_name' => $this->seller->business_name,
            ];
        }

        if (isset($this->bids_count)) {
            $data['bids_count'] = $this->bids_count;
        }

        // Wave 1 (E4): per-client watch state, only for an
        // authenticated site client. Medium fixes (M7): read the
        // preloaded withExists attribute when the controller
        // loaded it (one query for the whole page); fall back to
        // the single EXISTS query only when it was not preloaded.
        // withExists stores 0/1 (or true/false) - the ?? only
        // fires when the attribute is absent entirely, never on a
        // preloaded false.
        $siteClient = $request->user('site');

        if ($siteClient instanceof Client) {
            $data['is_watched'] = (bool) ($this->is_watched ?? Watchlist::where('auction_id', $this->id)
                ->where('client_id', $siteClient->id)
                ->exists());
        }

        return $data;
    }
}
