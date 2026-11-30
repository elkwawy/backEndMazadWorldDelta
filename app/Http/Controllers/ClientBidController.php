<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuctionResource;
use App\Http\Resources\BidResource;
use App\Models\Auction;
use App\Models\Bid;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Wave 1 (E3): the authenticated client's own bids and wins.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). Read-only queries on existing tables - no
 * migration was needed for this feature. The admin bids list
 * (GET /v1/bids) is untouched.
 */
class ClientBidController extends Controller
{
    use HttpResponses;

    public function myBids(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // The auction relation is loaded so BidResource can compute
        // the per-bid 'status' (won / lost / leading / outbid).
        //
        // Medium fixes (M7): the status used to cost up to two
        // queries PER bid (paid-order EXISTS + "latest at amount").
        // Both are preloaded for the whole page now:
        //   - the auction's PAID orders (the 'won' check reads the
        //     loaded collection instead of querying);
        //   - the latest bid id per (auction_id, bid_value) pair
        //     on the page, in ONE grouped query (ids grow with
        //     creation time, so MAX(id) is the latest bid at that
        //     amount). Each bid carries it as a non-persisted
        //     attribute the resource reads - it never leaks into
        //     the API output.
        $bids = $client->bids()
            ->with([
                // Medium fixes (M7): the nested AuctionResource
                // renders is_watched for the auction - preload the
                // flag here too, or the resource falls back to one
                // EXISTS query per bid's auction.
                'auction' => fn ($query) => $query->withExists([
                    'watchlists as is_watched' => fn ($q) => $q->where('client_id', $client->id),
                ]),
                'auction.orders' => fn ($query) => $query->where('status', 'paid'),
            ])
            ->orderBy('created_at', 'desc')
            ->paginate($this->perPage($request));

        $pageBids = $bids->getCollection();

        if ($pageBids->isNotEmpty()) {
            $latestIds = Bid::query()
                ->select('auction_id', 'bid_value', DB::raw('MAX(id) as latest_id'))
                ->where(function ($query) use ($pageBids) {
                    foreach ($pageBids as $bid) {
                        $query->orWhere(function ($sub) use ($bid) {
                            $sub->where('auction_id', $bid->auction_id)
                                ->where('bid_value', $bid->bid_value);
                        });
                    }
                })
                ->groupBy('auction_id', 'bid_value')
                ->get()
                ->mapWithKeys(fn ($row) => [
                    $row->auction_id.'|'.(float) $row->bid_value => (int) $row->latest_id,
                ]);

            foreach ($pageBids as $bid) {
                $bid->setAttribute(
                    'latest_bid_id_at_amount',
                    $latestIds->get($bid->auction_id.'|'.(float) $bid->bid_value)
                );
            }
        }

        return $this->successPaginated(
            $bids,
            BidResource::class,
            'My bids retrieved successfully'
        );
    }

    public function myWonAuctions(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // High fixes (H7): only auctions the client REALLY won -
        // the sale completed (status 'completed') or a paid order
        // exists for them. Being the winner while the order is
        // still unpaid ('awaiting_payment') - or after it expired
        // with no runner-up ('ended', winner_id kept per the
        // documented C3 decision) - is not a win: the winner may
        // never have paid.
        return $this->successPaginated(
            Auction::where('winner_id', $client->id)
                ->where(function ($query) use ($client) {
                    $query->where('status', 'completed')
                        ->orWhereHas('orders', fn ($orders) => $orders
                            ->where('status', 'paid')
                            ->where('client_id', $client->id));
                })
                ->orderBy('created_at', 'desc')
                ->paginate($this->perPage($request)),
            AuctionResource::class,
            'My won auctions retrieved successfully'
        );
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
