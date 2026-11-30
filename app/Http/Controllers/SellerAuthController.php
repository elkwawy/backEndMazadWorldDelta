<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterSellerRequest;
use App\Http\Requests\SellerLoginRequest;
use App\Http\Resources\SellerResource;
use App\Models\Seller;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Wave Final (H5): seller registration and login (public).
 *
 * The seller guard is 'seller' (Sanctum token, sellers provider -
 * see config/auth.php). Registration creates a 'pending' seller:
 * registering alone grants nothing - an admin must approve the
 * account (AdminSellerController) before the seller can create
 * auctions, and each auction then needs admin approval to go
 * live.
 *
 * Login status rule (documented choice): the password is checked
 * FIRST and every wrong password answers the same unified 401
 * 'Invalid credentials' as the admin and client logins, so the
 * account state is never leaked. A 'rejected' or 'suspended'
 * seller then gets 403. A 'pending' seller MAY log in (they get
 * a token and can see their own profile and auctions) but cannot
 * create auctions until approved - the 403 for pending sellers
 * happens at creation time (SellerAuctionController), not at
 * login, so a pending seller can still check their approval
 * state instead of being locked out entirely.
 */
class SellerAuthController extends Controller
{
    use HttpResponses;

    public function register(RegisterSellerRequest $request)
    {
        $validated = $request->validated();

        $seller = Seller::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            // Low fixes (L9): passed plain - the model's 'hashed'
            // cast hashes it once (see Seller::$casts).
            'password' => $validated['password'],
            'phone' => $validated['phone'] ?? null,
            'business_name' => $validated['business_name'] ?? null,
            'status' => 'pending',
        ]);

        return $this->success(
            $this->resourceArray(new SellerResource($seller)),
            'Seller registered successfully. Your account is pending admin approval.',
            201
        );
    }

    public function login(SellerLoginRequest $request)
    {
        $validated = $request->validated();

        // Medium fixes (M6): normalised lookup (see client login).
        $seller = Seller::where('email', strtolower(trim($validated['email'])))->first();

        // Unified 401 for both cases (unknown email / wrong
        // password), like the admin and client logins.
        if (! $seller || ! Hash::check($validated['password'], $seller->password)) {
            return $this->error(null, 'Invalid credentials', 401);
        }

        if ($seller->status === 'rejected') {
            return $this->error(null, 'Your seller account was rejected. Please contact the platform administration.', 403);
        }

        if ($seller->status === 'suspended') {
            return $this->error(null, 'Your seller account is suspended. Please contact the platform administration.', 403);
        }

        // 'pending' sellers may log in (see the class docblock):
        // they can view their profile and auctions, but creating
        // auctions answers 403 until an admin approves them.
        // Low fixes (L16): the token carries the 'seller' ability
        // (see Seller::TOKEN_ABILITIES) - enforced by the
        // `ability:seller` middleware on the /seller/* routes.
        $token = $seller->createToken('seller-token', Seller::TOKEN_ABILITIES)->plainTextToken;

        return $this->success(
            ['user' => $this->resourceArray(new SellerResource($seller)), 'token' => $token],
            'Login successful',
            200
        );
    }

    public function me(Request $request)
    {
        $seller = $this->seller($request);

        if (! $seller) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        return $this->success($this->resourceArray(new SellerResource($seller)), 'Seller profile retrieved successfully');
    }

    /**
     * Medium fixes (M25): seller logout - deletes the CURRENT
     * token only (same rule as the client and admin logouts).
     * There was no seller logout at all before this: a seller's
     * token lived until its 30-day expiry even after they asked
     * to log out.
     */
    public function logout(Request $request)
    {
        $request->user('seller')?->currentAccessToken()?->delete();

        return $this->success(null, 'Logged out successfully');
    }

    private function seller(Request $request): ?Seller
    {
        $seller = $request->user('seller') ?? $request->user();

        return $seller instanceof Seller ? $seller : null;
    }
}
