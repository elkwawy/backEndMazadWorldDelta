<?php

namespace App\Http\Controllers;

use App\Http\Resources\SellerResource;
use App\Models\Seller;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;

/**
 * Wave Final (H5): admin management of seller accounts.
 *
 * Every method here is admin-only: the constructor applies
 * auth:api + the admin gate (same pattern as
 * AdminOrderController). The admin is the manual verifier: there
 * is no automated KYC in this wave.
 *   - index: all sellers, newest first, optional ?status= filter;
 *   - approve: status 'approved' + verified_at = now;
 *   - reject: status 'rejected' + verified_at cleared (a
 *     rejected seller was never verified);
 *   - suspend: status 'suspended' (verified_at kept - the seller
 *     WAS verified once; re-approval is a fresh approve call).
 * Approving a seller does NOT publish their auctions: each draft
 * auction still needs its own approval (AuctionController::
 * approveAuction, POST /v1/auctions/{id}/approve).
 */
class AdminSellerController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api');
        $this->middleware('admin');
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'status' => 'nullable|in:pending,approved,rejected,suspended',
        ]);

        $query = Seller::query();

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return $this->successPaginated(
            $query->orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            SellerResource::class,
            'Sellers retrieved successfully'
        );
    }

    public function show($id)
    {
        $seller = Seller::findOrFail($id);

        return $this->success($this->resourceArray(new SellerResource($seller)), 'Seller found');
    }

    public function approve($id)
    {
        $seller = Seller::findOrFail($id);

        $seller->update([
            'status' => 'approved',
            'verified_at' => now(),
        ]);

        return $this->success($this->resourceArray(new SellerResource($seller->fresh())), 'Seller approved successfully');
    }

    public function reject($id)
    {
        $seller = Seller::findOrFail($id);

        $seller->update([
            'status' => 'rejected',
            'verified_at' => null,
        ]);

        // High fixes (H10): a rejected seller's tokens must die
        // with the rejection - otherwise the seller keeps a valid
        // token (up to 30 days) and can keep mutating auctions.
        $seller->tokens()->delete();

        return $this->success($this->resourceArray(new SellerResource($seller->fresh())), 'Seller rejected');
    }

    public function suspend($id)
    {
        $seller = Seller::findOrFail($id);

        $seller->update([
            'status' => 'suspended',
        ]);

        // High fixes (H10): same as reject() - suspension must
        // take effect immediately, not when the token expires.
        $seller->tokens()->delete();

        return $this->success($this->resourceArray(new SellerResource($seller->fresh())), 'Seller suspended');
    }
}
