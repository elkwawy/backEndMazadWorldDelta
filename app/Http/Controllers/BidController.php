<?php

namespace App\Http\Controllers;

use App\Http\Resources\BidResource;
use App\Models\Bid;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BidController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        // Phase 1: store() was removed. Every remaining method here
        // is admin-only bid management.
        $this->middleware('auth:api');
        $this->middleware('admin');
    }

    // Phase 1: store() REMOVED. It accepted client-supplied product
    // data and prices with no auction link, so anyone could submit
    // arbitrary "bids". Bid submission is now only
    // POST v1/auctions/Bidding/{auctionId}/place-bid (verified
    // Clients, BidService, transactional). POST /api/v1/bids now 404s.


    // عرض جميع المزايدات (GET)
    //
    // Dashboard QA (H6): the admin list never loaded the `auction`
    // relation, so BidResource::status was never computed for it.
    // It now loads `auction` (+ its PAID orders only - the 'won'
    // check in BidResource reads the loaded collection as paid
    // orders, so loading unfiltered orders would mislabel a
    // pending-payment winner as 'won') and preloads the
    // latest-bid-id-per-(auction, amount) exactly the way
    // ClientBidController::myBids does (one grouped query for the
    // whole page; the per-bid fallback queries still apply for any
    // caller that did not preload).
    // Dashboard QA (B17): optional ?auction_id= filter.
    public function index(Request $request)
    {
        $validated = $request->validate([
            'auction_id' => 'nullable|integer|exists:auctions,id',
        ]);

        $query = Bid::query()->with([
            'auction',
            'auction.orders' => fn ($orders) => $orders->where('status', 'paid'),
        ]);

        if ($request->has('is_read')) {
            $query->where('is_read', $request->boolean('is_read'));
        }

        if (! empty($validated['auction_id'])) {
            $query->where('auction_id', $validated['auction_id']);
        }

        $bids = $query->orderBy('created_at', 'desc')->paginate($this->perPage($request));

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
            'Bids retrieved successfully'
        );
    }

    // تمييز المزايدة كمقروءة (POST)
    public function markAsRead($id)
    {
        $bid = Bid::findOrFail($id);
        $bid->update(['is_read' => true]);

        return $this->success($this->resourceArray(new BidResource($bid)), 'Bid marked as read');
    }

    // حذف مزايدة (DELETE)
    //
    // High fixes (H2): deleting the highest bid used to leave
    // current_price pointing at a bid that no longer exists, so
    // the next manual bid had to beat a phantom price and
    // CloseExpiredAuctions picked a winner the price did not
    // match. Inside one transaction now: delete the bid, then
    // recalculate current_price from the highest REMAINING bid
    // (or the starting_price when none remain) and, on a closed
    // auction, move winner_id to the new highest bidder (or
    // NULL). A bid on an 'awaiting_payment' or 'completed'
    // auction can never be deleted: it has a linked order, and
    // deleting it would orphan the order and the payment.
    public function destroy($id)
    {
        $bid = Bid::findOrFail($id);
        /** @var \App\Models\Auction|null $auction the relation
         *  is typed as a generic Model by static analysis. */
        $auction = $bid->auction;

        if ($auction !== null && in_array($auction->status, ['awaiting_payment', 'completed'], true)) {
            return $this->error(null, 'Cannot delete a bid on an auction with a linked order', 409);
        }

        DB::transaction(function () use ($bid, $auction) {
            $bid->delete();

            if ($auction === null) {
                return;
            }

            // Low fixes (L8): the highest-bid ordering lives in
            // Auction::highestBidQuery now. The fallback below is
            // the recalc rule itself (highest remaining bid, or
            // the starting price when none remain) - NOT the
            // effective price, which would read the stale
            // current_price being recalculated here.
            $highest = $auction->highestBidQuery()->first();

            $auction->current_price = $highest !== null
                ? $highest->bid_value
                : $auction->starting_price;

            if ($auction->status === 'ended') {
                $auction->winner_id = $highest !== null ? $highest->client_id : null;
            }

            $auction->save();
        });

        return $this->success(null, 'Bid deleted successfully');
    }
}
