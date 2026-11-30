<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAutoBidRequest;
use App\Http\Resources\AutoBidResource;
use App\Models\AutoBid;
use App\Models\Client;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave 2-A (H1): the authenticated client's auto-bids.
 *
 * All routes live under the /site group with the auth:site guard
 * (see routes/api.php). A client can only ever set, list or
 * delete their own auto-bids: the client id always comes from
 * the token, never from the request body.
 *
 * Setting an auto-bid does NOT place a bid immediately: the
 * auto-bid only acts when another client bids (see
 * AutoBidService::processAfterBid, called from BidService).
 * A client has at most one auto-bid per auction: setting it again
 * updates the max of the existing row (200) instead of creating
 * a duplicate (201 on first create).
 */
class AutoBidController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->successPaginated(
            $client->autoBids()->with('auction')->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            AutoBidResource::class,
            'Auto-bids retrieved successfully'
        );
    }

    public function store(StoreAutoBidRequest $request)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // High fixes (H4): an unverified client must not be able
        // to set an auto-bid - the "verified clients only" rule
        // (Phase 1) had a complete hole here: the auto-bid would
        // fire on the next manual bid and place real Bid rows for
        // an unverified account. Same 403 as BidService.
        if (! $client->is_verified) {
            return $this->error(null, 'Please verify your account first', 403);
        }

        $validated = $request->validated();

        $autoBid = AutoBid::updateOrCreate(
            [
                'client_id' => $client->id,
                'auction_id' => $validated['auction_id'],
            ],
            [
                'max_amount' => $validated['max_amount'],
                'is_active' => true,
            ]
        );

        $code = $autoBid->wasRecentlyCreated ? 201 : 200;
        $message = $autoBid->wasRecentlyCreated
            ? 'Auto-bid created successfully'
            : 'Auto-bid updated successfully';

        return $this->success($this->resourceArray(new AutoBidResource($autoBid)), $message, $code);
    }

    public function destroy(Request $request, $auctionId)
    {
        $client = $this->client($request);

        if (! $client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        $autoBid = AutoBid::where('client_id', $client->id)
            ->where('auction_id', $auctionId)
            ->first();

        if (! $autoBid) {
            return $this->error(null, 'Auto-bid not found', 404);
        }

        $autoBid->delete();

        return $this->success(null, 'Auto-bid removed successfully');
    }

    private function client(Request $request): ?Client
    {
        $client = $request->user('site') ?? $request->user();

        return $client instanceof Client ? $client : null;
    }
}
