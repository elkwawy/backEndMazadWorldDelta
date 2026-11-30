<?php

namespace App\Http\Middleware;

use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * High fixes (H10): re-check that a client is verified on
 * privileged client WRITE endpoints.
 *
 * Must run AFTER the auth:site middleware (e.g. ['auth:site',
 * 'client.verified']), so $request->user('site') is the
 * authenticated Client. An unverified client gets a 403 JSON
 * response in the Phase 3 envelope - the same rule BidService
 * already enforces for manual bids, now enforced at the route
 * level for auto-bids, order confirmation, watchlist and price
 * alerts too.
 *
 * Non-clients pass through untouched: this middleware only judges
 * Client tokens (auth failures are the auth middleware's job).
 * Reads, /site/me and the OTP flow are deliberately NOT behind
 * this gate - an unverified client must still be able to read
 * their data and verify their account.
 */
class EnsureClientVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->user('site') ?? $request->user();

        if ($client instanceof Client && ! $client->is_verified) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your account first',
                'data' => null,
            ], 403);
        }

        return $next($request);
    }
}
