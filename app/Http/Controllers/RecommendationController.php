<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuctionResource;
use App\Models\Auction;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave Final (I4): rule-based recommendations, phase 1 - NO AI.
 *
 * Two endpoints, both read-only queries on existing data:
 *   - similar (PUBLIC): auctions like one given auction - same
 *     category, price in force within +-20% of the auction's
 *     price in force, status 'active', excluding the auction
 *     itself, ending soonest first, 10 per page;
 *   - recommended (auth:site): the client's top 2 interest
 *     categories (from their watchlists + their bids, counted
 *     together), active auctions in those categories they have
 *     NOT bid on, ending soonest first, 10 per page. A client
 *     with no watchlist and no bids (no history) falls back to
 *     active auctions ending soonest.
 *
 * "Price in force" is current_price, or starting_price when the
 * auction has no bids yet (current_price is NULL then). The +-20%
 * band is computed in PHP from the reference auction and applied
 * with COALESCE(current_price, starting_price) so auctions with
 * no bids yet are comparable on both sides. No new tables, no
 * tracking: the interest signal is the watchlist (Wave 1, E4)
 * and the bid history (Wave 1, E3) the platform already has.
 */
class RecommendationController extends Controller
{
    use HttpResponses;

    public function similar(Request $request, $id)
    {
        $auction = Auction::findOrFail($id);

        // Low fixes (L8): the price in force comes from the
        // model helper now (NULL when the auction has no price
        // at all - the band is skipped then, as before).
        $price = $auction->effectivePrice();

        $query = Auction::where('category_id', $auction->category_id)
            ->where('status', 'active')
            ->where('id', '!=', $auction->id);

        if ($price !== null) {
            $low = (float) $price * 0.8;
            $high = (float) $price * 1.2;

            // Test fixes: CAST both sides to REAL. PDO binds the float
            // bounds as strings, and on SQLite an INTEGER/REAL column
            // compared against a TEXT bound value uses SQLite's type
            // ordering (number < text), so BETWEEN never matched and
            // similar() always returned empty on the test database.
            // CAST works identically on MySQL (REAL = DOUBLE) and
            // SQLite, and keeps the values as bound parameters.
            $query->whereRaw('CAST(COALESCE(current_price, starting_price) AS REAL) BETWEEN CAST(? AS REAL) AND CAST(? AS REAL)', [$low, $high]);
        }

        return $this->successPaginated(
            $query->orderByRaw('end_time IS NULL')->orderBy('end_time', 'asc')->paginate(10),
            AuctionResource::class,
            'Similar auctions retrieved successfully'
        );
    }

    public function recommended(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Top 2 interest categories: watchlisted auctions' and
        // bid-on auctions' categories, counted together. A
        // category the client both watched and bid in counts
        // twice - that is intended: it is a stronger signal.
        $watchedCategoryIds = Auction::whereIn('id', $client->watchlists()->pluck('auction_id'))
            ->whereNotNull('category_id')
            ->pluck('category_id');

        $bidCategoryIds = Auction::whereIn('id', $client->bids()->whereNotNull('auction_id')->pluck('auction_id'))
            ->whereNotNull('category_id')
            ->pluck('category_id');

        $topCategoryIds = $watchedCategoryIds->merge($bidCategoryIds)
            ->countBy()
            ->sortDesc()
            ->take(2)
            ->keys()
            ->all();

        $query = Auction::where('status', 'active');

        if (! empty($topCategoryIds)) {
            $query->whereIn('category_id', $topCategoryIds)
                // Never recommend an auction the client already
                // bid on - they know it already.
                ->whereDoesntHave('bids', fn ($bidQuery) => $bidQuery->where('client_id', $client->id));
        }

        return $this->successPaginated(
            $query->orderByRaw('end_time IS NULL')->orderBy('end_time', 'asc')->paginate(10),
            AuctionResource::class,
            'Recommended auctions retrieved successfully'
        );
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
