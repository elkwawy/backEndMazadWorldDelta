<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuctionResource;
use App\Models\Auction;
use App\Models\Client;
use App\Models\Watchlist;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave 1 (E4): the authenticated client's watchlist.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). A client can only watch/unwatch for
 * themselves - the client id always comes from the token, never
 * from the request body.
 */
class WatchlistController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // The client's watched auctions, newest watched first. The
        // ordering uses a subquery on watchlists.created_at (the
        // watch time), not the auction's own created_at.
        // Medium fixes (M7): is_watched is preloaded for the page
        // (it is always true here, but the preload keeps the
        // resource from running one EXISTS query per row), plus
        // the relations / bids count the resource renders.
        $auctions = Auction::query()
            ->with(['category', 'winner', 'seller'])
            ->withCount('bids')
            ->withExists([
                'watchlists as is_watched' => fn ($query) => $query->where('client_id', $client->id),
            ])
            ->whereHas('watchlists', fn ($query) => $query->where('client_id', $client->id))
            ->orderByDesc(
                Watchlist::select('created_at')
                    ->whereColumn('watchlists.auction_id', 'auctions.id')
                    ->where('client_id', $client->id)
                    ->limit(1)
            )
            ->paginate($this->perPage($request));

        return $this->successPaginated($auctions, AuctionResource::class, 'Watchlist retrieved successfully');
    }

    public function store(Request $request, $auctionId)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $auction = Auction::find($auctionId);

        if (! $auction) {
            return $this->error(null, 'Auction not found', 404);
        }

        $existing = Watchlist::where('client_id', $client->id)
            ->where('auction_id', $auction->id)
            ->first();

        // Idempotent re-watch: already watched is a 200 with an
        // explicit message, not an error and not a duplicate row.
        if ($existing) {
            return $this->success($this->watchlistArray($existing), 'already watched', 200);
        }

        $watchlist = Watchlist::create([
            'client_id' => $client->id,
            'auction_id' => $auction->id,
        ]);

        return $this->success($this->watchlistArray($watchlist), 'Auction added to watchlist', 201);
    }

    public function destroy(Request $request, $auctionId)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $watchlist = Watchlist::where('client_id', $client->id)
            ->where('auction_id', $auctionId)
            ->first();

        if (! $watchlist) {
            return $this->error(null, 'Auction is not in your watchlist', 404);
        }

        $watchlist->delete();

        return $this->success(null, 'Auction removed from watchlist');
    }

    private function watchlistArray(Watchlist $watchlist): array
    {
        return [
            'id' => $watchlist->id,
            'client_id' => $watchlist->client_id,
            'auction_id' => $watchlist->auction_id,
            'created_at' => $watchlist->created_at,
            'updated_at' => $watchlist->updated_at,
        ];
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
