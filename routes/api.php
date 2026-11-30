<?php
use App\Http\Controllers\SiteAuthController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ClientBidController;
use App\Http\Controllers\PasswordResetController;
// Phase 3: TaskController import removed — the class never existed
// (and Task.php is deleted in this phase).
use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\AuctionController;
use App\Http\Controllers\HeroSectionController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\LatestNewsController;
use App\Http\Controllers\FeaturedSellerController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProductController;
// Phase 3: unused imports removed — Illuminate\Http\Request and
// ProductsController (a class that never existed) were imported
// but never used in this file.
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\BidController;
use App\Http\Controllers\WatchlistController;
use App\Http\Controllers\ClientOrderController;
use App\Http\Controllers\AutoBidController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Controllers\PlatformSettingController;
// Wave Final: seller accounts (H5), analytics (H6), scheduling
// (A5), fraud flags (A6), price alerts (I2), recommendations
// (I4), client management fix.
use App\Http\Controllers\AdminSellerController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ClientManagementController;
use App\Http\Controllers\FraudFlagController;
use App\Http\Controllers\PriceAlertController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\SellerAuctionController;
use App\Http\Controllers\SellerAuthController;
use App\Http\Controllers\ProfileController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded via withRouting() in bootstrap/app.php within a group
| which is assigned the "api" middleware group. Enjoy building your API!
|
*/

/* web site auction auth */
// Phase 2: login/register are throttled per IP to slow brute-force
// attempts (same pattern as verify-otp/resend-otp in Phase 0).
Route::middleware('throttle:site-login')->post('/site/login', [SiteAuthController::class, 'login']);
Route::middleware('throttle:site-register')->post('/site/register', [SiteAuthController::class, 'register']);
// Phase 0: OTP verification was previously unrouted (clients could never
// verify). Throttled to 5 attempts per minute per IP.
Route::middleware('throttle:site-verify-otp')->post('/site/verify-otp', [SiteAuthController::class, 'verifyOtp']);
Route::middleware('throttle:site-resend-otp')->post('/site/resend-otp', [SiteAuthController::class, 'resendOtp']);
Route::middleware(['auth:api', 'admin', 'ability:admin'])->get('/clients', [SiteAuthController::class, 'getAllClients']);

Route::middleware(['auth:site'])->group(function () {
    Route::post('/site/logout', [SiteAuthController::class, 'logout']);
    // Medium fixes (M17): explicit "log out everywhere".
    Route::post('/site/logout-all', [SiteAuthController::class, 'logoutAll']);
});

// Medium fixes (M28): password reset for clients (forgot /
// reset). Public, throttled 5/min per IP - same pattern as the
// OTP endpoints. The flow never leaks whether an email exists
// (see PasswordResetController).
Route::middleware('throttle:site-forgot-password')->post('/site/forgot-password', [PasswordResetController::class, 'forgotClient']);
Route::middleware('throttle:site-reset-password')->post('/site/reset-password', [PasswordResetController::class, 'resetClient']);

// Wave Final: client self-service profile (client management
// fix) + price alerts (I2) + recommendations (I4, personalised).
// Same auth:site group as above - the client id always comes
// from the token.
//
// High fixes (H9/H10): the /site routes are split in two.
// READS stay on plain auth:site (no throttle, no verified
// gate): an unverified client must still be able to read their
// data, their profile and the OTP flow. WRITES run under
// auth:site + a light throttle (60/min per client) and - for the
// privileged ones (watchlist, order confirmation, auto-bids,
// price alerts) - the client.verified gate: only verified
// clients may act. Marking notifications as read is throttled
// but needs no verification.
// Low fixes (L16): the reads run under `ability:read` - a
// token without it (e.g. a token issued before abilities
// existed, or a scoped-down token) gets 403 here. PATCH
// /site/me lives in the WRITES group below (ability:profile),
// not here: it is a write, even though it used to sit with
// the reads.
Route::middleware(['auth:site', 'ability:read'])->group(function () {
    Route::get('/site/notifications', [NotificationController::class, 'index']);
    Route::get('/site/watchlist', [WatchlistController::class, 'index']);
    Route::get('/site/my-bids', [ClientBidController::class, 'myBids']);
    Route::get('/site/my-won-auctions', [ClientBidController::class, 'myWonAuctions']);
    Route::get('/site/orders', [ClientOrderController::class, 'index']);
    Route::get('/site/orders/{id}', [ClientOrderController::class, 'show']);
    Route::get('/site/auto-bids', [AutoBidController::class, 'index']);
    Route::get('/site/me', [ClientManagementController::class, 'me']);
    Route::get('/site/price-alerts', [PriceAlertController::class, 'index']);
    Route::get('/site/recommended', [RecommendationController::class, 'recommended']);
});

Route::middleware(['auth:site', 'throttle:60,1'])->group(function () {
    Route::middleware('ability:profile')->patch('/site/me', [ClientManagementController::class, 'updateMe']);
    Route::middleware('ability:notify')->post('/site/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::middleware('ability:notify')->post('/site/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::middleware(['client.verified', 'ability:watch'])->post('/site/watchlist/{auctionId}', [WatchlistController::class, 'store']);
    Route::middleware(['client.verified', 'ability:watch'])->delete('/site/watchlist/{auctionId}', [WatchlistController::class, 'destroy']);
    Route::middleware(['client.verified', 'ability:order'])->post('/site/orders/{id}/confirm-payment', [ClientOrderController::class, 'confirmPayment']);
    Route::middleware(['client.verified', 'ability:auto-bid'])->post('/site/auto-bids', [AutoBidController::class, 'store']);
    Route::middleware(['client.verified', 'ability:auto-bid'])->delete('/site/auto-bids/{auctionId}', [AutoBidController::class, 'destroy']);
    Route::middleware(['client.verified', 'ability:alert'])->post('/site/price-alerts', [PriceAlertController::class, 'store']);
    Route::middleware(['client.verified', 'ability:alert'])->delete('/site/price-alerts/{id}', [PriceAlertController::class, 'destroy']);
});

// Wave Final (I4): similar auctions are PUBLIC (no token) - the
// recommendation is about one auction, not about a client.
Route::get('/site/auctions/{id}/similar', [RecommendationController::class, 'similar']);

// Wave Final (H5): seller registration/login are public and
// throttled per IP (same pattern as the client and admin logins).
Route::middleware('throttle:seller-register')->post('/seller/register', [SellerAuthController::class, 'register']);
Route::middleware('throttle:seller-login')->post('/seller/login', [SellerAuthController::class, 'login']);

// Wave Final (H5): seller self-service (auth:seller guard -
// sellers have their own tokens, never admin or client ones).
// High fixes (H10): /seller/me stays on plain auth:seller (a
// pending seller must still read their own status), but the
// auctions and orders endpoints also require an APPROVED seller
// (seller.approved) - a suspended/rejected seller's old token
// is revoked at suspend/reject time, and this gate is the
// second line of defence.
// Medium fixes (M25): POST /seller/logout (current token only).
// Low fixes (L16): `ability:seller` on both seller groups -
// a seller token is the only token that carries it.
Route::middleware(['auth:seller', 'ability:seller'])->group(function () {
    Route::get('/seller/me', [SellerAuthController::class, 'me']);
    Route::post('/seller/logout', [SellerAuthController::class, 'logout']);
});

// Medium fixes (M28): password reset for sellers (same pattern
// as the client reset routes above).
Route::middleware('throttle:seller-forgot-password')->post('/seller/forgot-password', [PasswordResetController::class, 'forgotSeller']);
Route::middleware('throttle:seller-reset-password')->post('/seller/reset-password', [PasswordResetController::class, 'resetSeller']);

Route::middleware(['auth:seller', 'seller.approved', 'ability:seller'])->group(function () {
    Route::get('/seller/auctions', [SellerAuctionController::class, 'index']);
    Route::post('/seller/auctions', [SellerAuctionController::class, 'store']);
    Route::get('/seller/orders', [SellerAuctionController::class, 'orders']);
});

// Wave 2-A: admin order management (E2). Admin-only: auth:api +
// the admin gate.
// Wave Final: admin sellers (H5), analytics (H6), auction
// publish/approve + admin auction list (A5/H5), fraud flags
// (A6), client management fix - same admin group.
// NOTE (Wave Final, super admin): the platform settings routes
// (v1/settings/*) were moved OUT of this group into their own
// super_admin group below - a staff admin must not be able to
// rewrite the commission model or the auto-bid tiers.
// Low fixes (L16): `ability:admin` on the admin, settings,
// users and logout groups - an admin token is the only token
// that carries it. The role gates (admin / super_admin) still
// decide WHO may do what; the ability proves the token is an
// admin token at all.
Route::middleware(['auth:api', 'admin', 'ability:admin'])->group(function () {
    Route::get('/v1/orders', [AdminOrderController::class, 'index']);
    Route::get('/v1/orders/{id}', [AdminOrderController::class, 'show']);
    Route::post('/v1/orders/{id}/mark-paid', [AdminOrderController::class, 'markPaid']);
    Route::post('/v1/orders/{id}/cancel', [AdminOrderController::class, 'cancel']);
    Route::get('/v1/sellers', [AdminSellerController::class, 'index']);
    Route::get('/v1/sellers/{id}', [AdminSellerController::class, 'show']);
    Route::post('/v1/sellers/{id}/approve', [AdminSellerController::class, 'approve']);
    Route::post('/v1/sellers/{id}/reject', [AdminSellerController::class, 'reject']);
    Route::post('/v1/sellers/{id}/suspend', [AdminSellerController::class, 'suspend']);
    Route::get('/v1/auctions', [AuctionController::class, 'adminIndex']);
    Route::post('/v1/auctions/{id}/approve', [AuctionController::class, 'approveAuction']);
    Route::post('/v1/auctions/{id}/publish', [AuctionController::class, 'publish']);
    Route::get('/v1/analytics/overview', [AnalyticsController::class, 'overview']);
    Route::post('/v1/analytics/refresh', [AnalyticsController::class, 'refresh']);
    Route::get('/v1/fraud-flags', [FraudFlagController::class, 'index']);
    Route::post('/v1/fraud-flags/{id}/review', [FraudFlagController::class, 'review']);
    Route::post('/v1/fraud-flags/{id}/dismiss', [FraudFlagController::class, 'dismiss']);
    Route::get('/v1/clients/{id}', [ClientManagementController::class, 'show']);
    Route::put('/v1/clients/{id}', [ClientManagementController::class, 'update']);
    Route::delete('/v1/clients/{id}', [ClientManagementController::class, 'destroy']);
});

// Wave Final (super admin): platform settings (H4 commission +
// H1 auto-bid tiers) are OWNER-only now - auth:api +
// super_admin. A staff admin gets 403 here. The
// PlatformSettingController constructor enforces the same gate,
// so the routes are protected at both levels.
Route::middleware(['auth:api', 'super_admin', 'ability:admin'])->group(function () {
    Route::get('/v1/settings', [PlatformSettingController::class, 'index']);
    Route::put('/v1/settings/commission', [PlatformSettingController::class, 'updateCommission']);
    Route::put('/v1/settings/auto-bid-tiers', [PlatformSettingController::class, 'updateAutoBidTiers']);
    // Dashboard QA (B31): edit the fraud-detection thresholds
    // (fraud_velocity_threshold, fraud_velocity_window_minutes,
    // fraud_new_account_age_hours, fraud_new_account_amount).
    // Same super_admin group as the other settings routes.
    Route::put('/v1/settings/fraud-thresholds', [PlatformSettingController::class, 'updateFraudThresholds']);
});

// Phase 2: admin login is throttled per IP to slow brute-force
// attempts (same pattern as verify-otp/resend-otp in Phase 0).
// Critical fix C4: the public POST /register route that used to
// sit here is DELETED. It let anyone on the internet create a
// full admin account (role defaults to 'admin') and receive a
// Sanctum token. Staff accounts are now created ONLY via
// POST /v1/users/create (super_admin) or via
// `php artisan user:promote`.
Route::middleware('throttle:login')->post('/login', [AuthController::class, 'login']);

// Medium fixes (M28): password reset for admins (same pattern as
// the client / seller reset routes).
Route::middleware('throttle:forgot-password')->post('/forgot-password', [PasswordResetController::class, 'forgotAdmin']);
Route::middleware('throttle:reset-password')->post('/reset-password', [PasswordResetController::class, 'resetAdmin']);

// Round 2 fix 3: self-service profile for staff admins.
// A plain admin cannot reach v1/users/* (super_admin-only),
// so PUT /v1/profile lets any admin token update ONLY its own
// name/email/password. No super_admin gate on purpose; 'role'
// is never accepted (see UpdateProfileRequest).
Route::middleware(['auth:api', 'ability:admin'])->put('/v1/profile', [ProfileController::class, 'update']);

// Wave Final (super admin): user management is OWNER-only.
// The explicit middleware here states the rule at route level;
// the UserController constructor enforces the same gate, so the
// routes are protected at both levels.
Route::prefix('v1/users')->middleware(['auth:api', 'super_admin', 'ability:admin'])->controller(UserController::class)->group(function () {
    Route::get('getAllUsers', 'index');
    Route::get('singleUser/{id}', 'showSingleUser');
    Route::post('create', 'create');
    Route::post('update/{id}', 'updateUser');
    Route::delete('delete/{id}', 'delete');
});

Route::prefix('v1/LatestNews')->controller(LatestNewsController::class)->group(callback: function () {
    Route::get('', 'index');
    Route::get('show/{id}', 'show');
    // Low fixes (L16): the write routes carry the admin ability
    // check at route level (the constructor also enforces
    // auth:api + admin - the ability is the extra layer). The
    // public GET routes above stay untouched.
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'store');
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'kill');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
});

Route::prefix('v1/featured-sellers')->controller(FeaturedSellerController::class)->group(callback: function () {
    Route::get('', 'index');
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'create');
    Route::get('show/{id}', 'show');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'kill');
});

Route::prefix('v1/faqs')->controller(FaqController::class)->group(callback: function () {
    Route::get('', 'index');
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'store');
    Route::get('showSingleFaq/{id}', 'showSingleFaq');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'kill');
});

Route::prefix('v1/hero-section')->controller(HeroSectionController::class)->group(function () {
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'create');
    Route::get('show', 'index');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
    // Round 2 fix 1: delete was genuinely missing (no destroy, no
    // route). Same guards as update: auth:api + ability:admin.
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'destroy');
});

Route::prefix('v1/category')->controller(CategoryController::class)->group(function () {
    Route::get('show', 'index');
    Route::get('singleCategory/{id}', 'showSingleCategory');
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'create');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'kill');
});

Route::prefix('v1/auctions')->controller(AuctionController::class)->group(function () {
    Route::get('show', 'index');
    Route::get('showSingleAuction/{id}', 'showSingleAuction');
    // Low fixes (L16): creating an auction needs an admin token
    // with the 'admin' ability (the constructor also enforces
    // auth:api + admin).
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'create');
    Route::post('Bidding/{auctionId}/place-bid', 'placeBid');
    // Medium fixes (M29): a real middleware layer on update/kill.
    // Either the admin guard (api) or the seller guard may
    // authenticate - 401 when neither does - so the endpoints are
    // never unguarded even if resolveActor() changes. The
    // ownership logic itself still lives in resolveActor().
    // Low fixes (L16): the ability check accepts EITHER ability
    // ('abilities' = ANY, not ALL) - an admin token carries
    // 'admin', a seller token carries 'seller'.
    Route::post('update/{id}', 'update')->middleware(['auth:api,seller', 'abilities:admin,seller']);
    Route::delete('delete/{id}', 'kill')->middleware(['auth:api,seller', 'abilities:admin,seller']);
});

Route::prefix('v1/products')->controller(ProductController::class)->group(function () {
    Route::get('', 'index');
    Route::get('{id}', 'show');
    Route::middleware(['auth:api', 'ability:admin'])->post('create', 'store');
    Route::middleware(['auth:api', 'ability:admin'])->post('update/{id}', 'update');
    Route::middleware(['auth:api', 'ability:admin'])->delete('delete/{id}', 'destroy');
});

Route::prefix('v1/contact')->controller(ContactController::class)->group(function () {
    // High fixes (H9): the public contact form had no auth and no
    // throttle at all - anyone could flood it. Strict 3/min per IP.
    Route::middleware('throttle:3,1')->post('', 'store'); // إرسال رسالة
    // Low fixes (L16): the admin-only contact routes carry the
    // admin ability check at route level (the constructor also
    // enforces auth:api + admin). The public store() above stays
    // untouched - anyone may send a message.
    Route::middleware(['auth:api', 'ability:admin'])->get('', 'index'); // عرض الرسائل
    Route::middleware(['auth:api', 'ability:admin'])->post('/{id}/mark-as-read', 'markAsRead'); // تمييز كمقروءة
    Route::middleware(['auth:api', 'ability:admin'])->delete('/{id}', 'destroy'); // حذف رسالة
});

Route::prefix('v1/bids')->controller(BidController::class)->group(function () {
    // Phase 1: POST /api/v1/bids (store) removed. Bid submission is
    // only POST v1/auctions/Bidding/{auctionId}/place-bid.
    // Low fixes (L16): the admin-only bid routes carry the admin
    // ability check at route level (the constructor also enforces
    // auth:api + admin).
    Route::middleware(['auth:api', 'ability:admin'])->get('', 'index'); // عرض جميع المزايدات
    Route::middleware(['auth:api', 'ability:admin'])->post('/{id}/mark-as-read', 'markAsRead'); // تمييز كمقروءة
    Route::middleware(['auth:api', 'ability:admin'])->delete('/{id}', 'destroy'); // حذف مزايدة
});

Route::group(['middleware' => ['auth:api', 'ability:admin']], function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    // Medium fixes (M17): explicit "log out everywhere".
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
});
