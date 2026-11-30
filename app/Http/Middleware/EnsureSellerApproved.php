<?php

namespace App\Http\Middleware;

use App\Models\Seller;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * High fixes (H10): only an APPROVED seller may use the seller
 * self-service endpoints.
 *
 * Must run AFTER the auth:seller middleware (e.g. ['auth:seller',
 * 'seller.approved']), so $request->user('seller') is the
 * authenticated Seller. A seller in any other status (pending,
 * rejected, suspended) gets a 403 JSON response in the Phase 3
 * envelope.
 *
 * Non-sellers pass through untouched: this middleware only judges
 * Seller tokens (auth failures are the auth middleware's job).
 * GET /seller/me is deliberately NOT behind this gate - a pending
 * seller must still be able to read their own status.
 */
class EnsureSellerApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $seller = $request->user('seller') ?? $request->user();

        if ($seller instanceof Seller && $seller->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden. Your seller account must be approved.',
                'data' => null,
            ], 403);
        }

        return $next($request);
    }
}
