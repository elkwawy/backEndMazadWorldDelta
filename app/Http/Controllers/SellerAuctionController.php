<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAuctionRequest;
use App\Http\Resources\AuctionResource;
use App\Http\Resources\OrderResource;
use App\Models\Auction;
use App\Models\Order;
use App\Models\Seller;
use App\Services\FileUploadService;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave Final (H5): the authenticated seller's own auctions and
 * orders.
 *
 * All routes live under the /seller group with the auth:seller
 * guard (see routes/api.php). A seller can only ever see or
 * create for themselves - the seller id always comes from the
 * token, never from the request body.
 *
 *   - index: the seller's own auctions, every status (including
 *     drafts - drafts are never public, but the seller must see
 *     them to know what is waiting for approval);
 *   - store: only an APPROVED seller may create, and the auction
 *     is always created as 'draft' with seller_id forced to the
 *     authenticated seller - the seller may NOT set status or
 *     seller_id themselves (any status in the request is ignored,
 *     and seller_id is not even a validated field);
 *   - orders: only orders belonging to the seller's own auctions
 *     (a seller never sees another seller's sales).
 *
 * Updating / deleting auctions is NOT done here: sellers use the
 * existing /v1/auctions/update/{id} and /v1/auctions/delete/{id}
 * endpoints, where AuctionController resolves the caller (admin
 * or seller) and enforces ownership - a seller may only touch
 * auctions whose seller_id is their own id.
 */
class SellerAuctionController extends Controller
{
    use HttpResponses;

    public function index(Request $request)
    {
        $seller = $this->seller($request);

        if (! $seller) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->successPaginated(
            $seller->auctions()->with('seller')->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            AuctionResource::class,
            'Seller auctions retrieved successfully'
        );
    }

    public function store(StoreAuctionRequest $request)
    {
        $seller = $this->seller($request);

        if (! $seller) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Only an approved seller may list. A pending seller gets
        // 403 here (they could log in, but they may not create
        // until an admin approves them); rejected / suspended
        // sellers cannot hold a token that reaches this point, but
        // the check is kept so the rule does not depend on login.
        if ($seller->status !== 'approved') {
            return $this->error(null, 'Your seller account must be approved before you can create auctions', 403);
        }

        $validated = $request->validated();
        unset($validated['status'], $validated['seller_id']);

        $paths = app(FileUploadService::class)->storeMany($validated['images'], 'auctions');

        // Medium fixes (M8): same cleanup as AuctionController::create
        // - a failed insert after the upload deletes the files again.
        try {
            $auction = Auction::create(array_merge($validated, [
                // Medium fixes (M13): images are a JSON array now.
                'images' => $paths,
                // Dashboard QA (H12): current_price is never
                // client-set (StoreAuctionRequest prohibits it,
                // and the seller controller never accepted it
                // separately) - it starts NULL and moves only
                // through bidding.
                'current_price' => null,
                // Forced, never from the request: the auction belongs
                // to this seller and starts as a draft. An admin
                // approves it (POST /v1/auctions/{id}/approve) before
                // it can ever go live.
                'seller_id' => $seller->id,
                'status' => 'draft',
            ]));
        } catch (\Throwable $e) {
            app(FileUploadService::class)->deleteMany($paths);

            throw $e;
        }

        return $this->success(
            $this->resourceArray(new AuctionResource($auction->load('seller'))),
            'Auction created successfully. It is a draft until an admin approves it.',
            201
        );
    }

    public function orders(Request $request)
    {
        $seller = $this->seller($request);

        if (! $seller) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        // Only orders of the seller's own auctions. The subquery
        // keeps this a single query - no auction ids are loaded
        // into PHP first.
        return $this->successPaginated(
            Order::whereHas('auction', fn ($query) => $query->where('seller_id', $seller->id))
                ->with(['auction', 'client'])
                ->orderBy('created_at', 'desc')
                ->paginate($this->perPage($request)),
            OrderResource::class,
            'Seller orders retrieved successfully'
        );
    }

    private function seller(Request $request): ?Seller
    {
        $seller = $request->user('seller') ?? $request->user();

        return $seller instanceof Seller ? $seller : null;
    }
}
