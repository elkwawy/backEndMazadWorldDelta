<?php

namespace App\Http\Controllers;

use App\Events\BidPlaced;
use App\Exceptions\BidException;
use App\Http\Requests\StoreAuctionRequest;
use App\Http\Requests\UpdateAuctionRequest;
use App\Http\Resources\AuctionResource;
use App\Http\Resources\BidResource;
use App\Models\Auction;
use App\Models\Client;
use App\Models\Seller;
use App\Models\User;
use App\Services\BidService;
use App\Services\FileUploadService;
use App\Traits\HttpResponses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuctionController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        // Wave Final: 'update' and 'kill' are excepted from the
        // constructor middlewares because a SELLER may call them
        // on their own auctions (auth:seller) - the constructor
        // only knows the admin guard. The methods resolve the
        // caller themselves (resolveActor) and answer 401 when
        // neither an admin nor a seller token is present.
        // Medium fixes (M29): the routes themselves now also carry
        // auth:api,seller middleware (see routes/api.php), so the
        // endpoints are never unguarded even if resolveActor()
        // changes - this exception is about WHICH guard may call,
        // not about skipping auth.
        // 'adminIndex', 'publish' and 'approveAuction' are
        // excepted for the same structural reason: their auth
        // (auth:api + admin) is applied on the route group in
        // routes/api.php instead.
        $this->middleware('auth:api')->except(['index', 'showSingleAuction', "placeBid", 'update', 'kill', 'adminIndex', 'publish', 'approveAuction']);
        $this->middleware('admin')->except(['index', 'showSingleAuction', "placeBid", 'update', 'kill', 'adminIndex', 'publish', 'approveAuction']);
        // Phase 1: only verified Clients may bid. Admin tokens (api
        // guard) and anonymous callers get 401 from the middleware.
        $this->middleware('auth:site')->only('placeBid');
        // High fixes (H10): re-check verification at the route
        // level for bids too (BidService already checks, this is
        // the same rule one layer up).
        $this->middleware('client.verified')->only('placeBid');
        // High fixes (H9): place-bid is a full transaction with a
        // row lock + up to 50 auto-bid rounds + notifications, so
        // one client (or bot) could flood an auction without a
        // cap. 30/min per client is plenty for human bidding.
        // Registered after auth:site, so the throttle key is the
        // client id, not the shared IP.
        $this->middleware('throttle:30,1')->only('placeBid');
        // Low fixes (L16): bidding needs the 'bid' ability.
        // Registered AFTER auth:site above, so a token is
        // authenticated before the ability is checked (the
        // ability middleware 401s when there is no token at all).
        $this->middleware('ability:bid')->only('placeBid');
    }

    /**
     * Wave 1 (E5): search & filters, all optional.
     * - q: full-text search on title and description (MATCH ...
     *   AGAINST on MySQL, LIKE on SQLite - medium fixes, M15).
     * - min_price / max_price: numeric, applied to the price in
     *   force (COALESCE(current_price, starting_price) - medium
     *   fixes, M15): an auction with no bids yet is filtered by
     *   its starting price, not excluded outright.
     * - status: active | ended.
     * - ending_soon=1: active auctions whose end_time is within the
     *   next 24 hours.
     * - sort: latest (created_at desc, the historical default),
     *   ending_soonest (end_time asc, auctions without end_time
     *   last), price_asc, price_desc (current_price, NULLs last).
     * The historical ?categoryId= filter is unchanged.
     *
     * Wave Final (A5): the PUBLIC list never shows 'draft' or
     * 'scheduled' auctions - seller drafts are never public, and
     * a scheduled auction must not be visible (or biddable) before
     * its publish time. Admins use adminIndex (GET /v1/auctions)
     * for the full list, all statuses included.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:255',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0',
            // Wave 2-A (E2): new statuses 'awaiting_payment' (winner
            // has 24h to pay) and 'completed' (order paid).
            'status' => 'nullable|in:active,ended,awaiting_payment,completed',
            'ending_soon' => 'nullable|in:0,1',
            'sort' => 'nullable|in:latest,ending_soonest,price_asc,price_desc',
            'categoryId' => 'nullable|integer',
        ]);

        $auctions = $this->listQuery($request, $validated, true)->paginate($this->perPage($request));

        return $this->successPaginated($auctions, AuctionResource::class, 'Auctions found');
    }

    /**
     * Wave Final (A5): the ADMIN auction list (GET /v1/auctions,
     * auth:api + admin via the route group). The same filters and
     * sorting as the public list (see listQuery), but ALL statuses
     * are visible - including 'draft' and 'scheduled' - and the
     * status filter accepts them too.
     */
    public function adminIndex(Request $request)
    {
        $validated = $request->validate([
            'q' => 'nullable|string|max:255',
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0',
            'status' => 'nullable|in:active,ended,awaiting_payment,completed,draft,scheduled',
            'ending_soon' => 'nullable|in:0,1',
            'sort' => 'nullable|in:latest,ending_soonest,price_asc,price_desc',
            'categoryId' => 'nullable|integer',
            // Dashboard QA (M17 / B30): filter by the seller who
            // listed the auction. Applied ONLY here, after
            // listQuery() - listQuery() is shared with the public
            // index, so the filter must never leak into it.
            'seller_id' => 'nullable|integer|exists:sellers,id',
        ]);

        $query = $this->listQuery($request, $validated, false);

        if (! empty($validated['seller_id'])) {
            $query->where('seller_id', $validated['seller_id']);
        }

        $auctions = $query->paginate($this->perPage($request));

        return $this->successPaginated($auctions, AuctionResource::class, 'Auctions found');
    }

    /**
     * Wave Final (A5): the shared list query for index() and
     * adminIndex(). $publicOnly adds the draft/scheduled
     * exclusion; everything else (filters, sorting) is identical,
     * so the two lists can never drift apart.
     *
     * Medium fixes (M7): the relations the resource renders
     * (category / winner / seller) and the bids count are eager
     * loaded here - one query each for the whole page, instead of
     * one per auction. The per-client watch state is loaded with
     * withExists (one query for the page) when a site client is
     * authenticated, so AuctionResource never runs its own EXISTS
     * query per row (see there for the fallback).
     */
    private function listQuery(Request $request, array $validated, bool $publicOnly): Builder
    {
        $query = Auction::query()
            ->with(['category', 'winner', 'seller'])
            ->withCount('bids');

        // Medium fixes (M7): one EXISTS per page, not per auction.
        $siteClient = $request->user('site');

        if ($siteClient instanceof Client) {
            $query->withExists([
                'watchlists as is_watched' => fn ($q) => $q->where('client_id', $siteClient->id),
            ]);
        }

        // Wave Final (A5): drafts and scheduled auctions are never
        // public, whatever the caller asked for.
        if ($publicOnly) {
            $query->whereNotIn('status', ['draft', 'scheduled']);
        }

        if ($request->has('categoryId')) {
            $query->where('category_id', $request->categoryId);
        }

        // Medium fixes (M15): full-text search on MySQL
        // (MATCH ... AGAINST, using the FULLTEXT index from
        // migration 000010), LIKE fallback on SQLite (the test
        // suite) and any other driver. NOTE: MySQL's natural
        // language search ignores words shorter than ft_min_word_len
        // (4 by default), so a 1-3 letter query matches nothing on
        // MySQL while LIKE would have matched it on SQLite - that
        // is a MySQL FULLTEXT limitation, not a bug in this query.
        if (! empty($validated['q'])) {
            $q = $validated['q'];

            if (DB::getDriverName() === 'mysql') {
                $query->whereRaw(
                    'MATCH(title, description) AGAINST(? IN NATURAL LANGUAGE MODE)',
                    [$q]
                );
            } else {
                $query->where(function ($sub) use ($q) {
                    $sub->where('title', 'like', '%'.$q.'%')
                        ->orWhere('description', 'like', '%'.$q.'%');
                });
            }
        }

        // Medium fixes (M15): the price filter applies to the
        // price IN FORCE - current_price, or starting_price when
        // the auction has no bids yet. The old filter used
        // current_price only, so an auction with no bids was
        // excluded by ANY price filter even when its starting
        // price was inside the range. The values are interpolated
        // as floats (not bound): COALESCE(...) has no column
        // affinity, so a bound string ('200') would compare as
        // TEXT in SQLite and never match a number. The values
        // passed the 'numeric' validation and are cast to float,
        // so interpolation cannot inject anything.
        if (isset($validated['min_price'])) {
            $query->whereRaw('COALESCE(current_price, starting_price) >= '.(float) $validated['min_price']);
        }

        if (isset($validated['max_price'])) {
            $query->whereRaw('COALESCE(current_price, starting_price) <= '.(float) $validated['max_price']);
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (($validated['ending_soon'] ?? null) === '1') {
            $query->where('status', 'active')
                ->whereNotNull('end_time')
                ->where('end_time', '>', now())
                ->where('end_time', '<=', now()->addHours(24));
        }

        // Sorting. 'end_time IS NULL' / 'current_price IS NULL' put
        // NULLs last in both directions (MySQL and SQLite agree on
        // the 0/1 ordering of the boolean expression).
        switch ($validated['sort'] ?? 'latest') {
            case 'ending_soonest':
                $query->orderByRaw('end_time IS NULL')->orderBy('end_time', 'asc');
                break;
            case 'price_asc':
                $query->orderByRaw('current_price IS NULL')->orderBy('current_price', 'asc');
                break;
            case 'price_desc':
                $query->orderByRaw('current_price IS NULL')->orderBy('current_price', 'desc');
                break;
            case 'latest':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        return $query;
    }

    public function showSingleAuction(Request $request, $id)
    {
        $auction = Auction::withCount('bids')->findOrFail($id);
        $auction->load(['category', 'winner']);

        // Medium fixes (M7): the watch flag for the page (one
        // auction here) comes preloaded too, so the resource never
        // runs its own EXISTS query for it.
        $siteClient = $request->user('site');

        if ($siteClient instanceof Client) {
            $auction->loadExists([
                'watchlists as is_watched' => fn ($q) => $q->where('client_id', $siteClient->id),
            ]);
        }

        // Wave Final (A5/H5): a draft or scheduled auction is not
        // public, even by direct id - it answers 404 unless the
        // caller is an admin or the seller who owns it. Any other
        // status is public exactly as before.
        if (in_array($auction->status, ['draft', 'scheduled'], true)) {
            $actor = $this->resolveActor($request);

            $allowed = ($actor !== null && $actor['type'] === 'admin')
                || ($actor !== null && $actor['type'] === 'seller'
                    && $auction->seller_id !== null
                    && (int) $auction->seller_id === (int) $actor['user']->id);

            if (! $allowed) {
                return $this->error(null, 'Auction not found', 404);
            }
        }

        return $this->success($this->resourceArray(new AuctionResource($auction)), 'Auction found');
    }

    public function create(StoreAuctionRequest $request)
    {
        // php artisan storage:link
        $validated = $request->validated();

        $paths = app(FileUploadService::class)->storeMany($validated['images'], 'auctions');

        // Medium fixes (M8): if the DB insert fails AFTER the
        // files were stored, the uploaded files are deleted again
        // - otherwise every failed create leaves orphan files on
        // the disk forever.
        try {
            $auction = Auction::create(array_merge($validated, [
                // Medium fixes (M13): images are a JSON array now,
                // not a comma-separated string.
                'images' => $paths,
                // Dashboard QA (H12): current_price is never
                // client-set (StoreAuctionRequest prohibits it) -
                // it starts NULL and moves only through bidding.
                'current_price' => null,
            ]));
        } catch (\Throwable $e) {
            app(FileUploadService::class)->deleteMany($paths);

            throw $e;
        }

        // QA mandate (2026-11-30) — L1: the freshly created model
        // does not carry the DB defaults (status 'active',
        // anti_sniping_enabled, extend_minutes), so the response
        // showed them as null while the row stored the defaults.
        // Refresh once so the response matches what is stored
        // (same pattern as the bids_count refresh in the
        // place-bid path).
        $auction->refresh();

        return $this->success($this->resourceArray(new AuctionResource($auction)), 'Auction created successfully', 201);
    }

    public function update(UpdateAuctionRequest $request, $id)
    {
        $auction = Auction::findOrFail($id);

        // Wave Final (H5): who is calling? An admin may update
        // anything; a seller may update ONLY their own auctions
        // (seller_id == their id) and may NOT change the status or
        // the seller_id - sellers can never publish their own
        // auctions or move them to another seller. Anyone else
        // (no token, client token) gets 401.
        $actor = $this->resolveActor($request);

        if ($actor === null) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        if ($actor['type'] === 'seller') {
            if ($auction->seller_id === null || (int) $auction->seller_id !== (int) $actor['user']->id) {
                return $this->error(null, 'You can only manage your own auctions', 403);
            }

            // High fixes (H3): a seller may edit ONLY their own
            // DRAFT auctions, and only title / description /
            // images. Any change to a live auction needs an admin
            // - a seller must never be able to move the price, the
            // deadline or the reserve of an auction people are
            // already bidding on.
            if ($auction->status !== 'draft') {
                return $this->error(null, 'Only draft auctions can be edited by sellers. Changes to live auctions require admin approval.', 403);
            }
        }

        $validated = $request->validated();

        // High fixes (H3): once the first bid exists, the money
        // and time terms are frozen - starting_price, end_time and
        // reserve_price can no longer move, for admins and sellers
        // alike. Changing them under live bids would void every
        // guarantee BidService makes (and let a seller lower the
        // reserve after bidding started, or stretch the deadline
        // to favour a friend). 409 with a clear message.
        $hasBids = $auction->bids()->exists();

        if ($hasBids) {
            foreach (['starting_price', 'end_time', 'reserve_price'] as $frozen) {
                if (array_key_exists($frozen, $validated)) {
                    return $this->error(null, "Cannot change {$frozen} after bidding has started", 409);
                }
            }
        }

        $data = $validated;
        unset($data['images'], $data['existing_images']);

        if ($actor['type'] === 'seller') {
            unset($data['status'], $data['seller_id']);
            // High fixes (H3): sellers edit title / description /
            // images only - every other validated field is
            // stripped, even on drafts.
            $data = array_intersect_key($data, array_flip(['title', 'description']));
        }

        // Dashboard QA (B22): image management. Behaviour matrix:
        //   - neither `images` nor `existing_images` -> keep all;
        //   - only `existing_images` -> keep exactly those listed
        //     (unknown values ignored), delete the rest;
        //   - only `images` -> replace all (the old behaviour);
        //   - both -> kept existing + newly stored files.
        // Only the removed old files are deleted from storage.
        // A seller editing a draft gets the same behaviour (their
        // editable fields are still title / description / images).
        $hasNewImages = isset($validated['images']);
        $hasExistingImages = array_key_exists('existing_images', $validated);

        if ($hasNewImages || $hasExistingImages) {
            $oldPaths = $auction->storedImagePaths();

            $keptPaths = [];

            if ($hasExistingImages) {
                $wanted = array_map(
                    fn ($value) => $this->normalizeStoredImagePath((string) $value),
                    $validated['existing_images']
                );

                // array_intersect keeps the auction's own order and
                // drops anything that is not a current stored path.
                $keptPaths = array_values(array_intersect($oldPaths, $wanted));
            }

            $newPaths = $hasNewImages
                ? app(FileUploadService::class)->storeMany($validated['images'], 'auctions')
                : [];

            $finalPaths = array_merge($keptPaths, $newPaths);
            $removedPaths = array_diff($oldPaths, $keptPaths);

            try {
                $auction->update(array_merge($data, ['images' => $finalPaths]));
            } catch (\Throwable $e) {
                app(FileUploadService::class)->deleteMany($newPaths);

                throw $e;
            }

            app(FileUploadService::class)->deleteMany(array_values($removedPaths));
        } else {
            $auction->update($data);
        }

        return $this->success($this->resourceArray(new AuctionResource($auction->fresh())), 'Auction updated successfully');
    }

    public function kill(Request $request, $id)
    {
        $auction = Auction::findOrFail($id);

        // Wave Final (H5): same ownership rule as update() - an
        // admin may delete anything, a seller only their own
        // auctions, anyone else gets 401.
        $actor = $this->resolveActor($request);

        if ($actor === null) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        if ($actor['type'] === 'seller') {
            if ($auction->seller_id === null || (int) $auction->seller_id !== (int) $actor['user']->id) {
                return $this->error(null, 'You can only manage your own auctions', 403);
            }
        }

        $oldPaths = $auction->storedImagePaths();
        app(FileUploadService::class)->deleteMany($oldPaths);

        $auction->delete();

        return $this->success(null, 'Auction deleted successfully');
    }

    /**
     * Wave Final (A5): publish an auction manually (admin only,
     * POST /v1/auctions/{id}/publish).
     *   - draft -> 'active' when start_time has passed (or is
     *     NULL), otherwise 'scheduled' with published_at =
     *     start_time (the job then publishes it when the time
     *     comes);
     *   - scheduled -> 'active' when both published_at and
     *     start_time have passed, otherwise 409 (not ready yet);
     *   - any other status -> 409 (only drafts and scheduled
     *     auctions can be published).
     */
    public function publish($id)
    {
        $auction = Auction::findOrFail($id);

        if ($auction->status === 'draft') {
            if ($auction->start_time === null || $auction->start_time->lte(now())) {
                $auction->update([
                    'status' => 'active',
                    'published_at' => now(),
                ]);
            } else {
                $auction->update([
                    'status' => 'scheduled',
                    'published_at' => $auction->start_time,
                ]);
            }

            return $this->success(
                $this->resourceArray(new AuctionResource($auction->fresh())),
                'Auction published successfully'
            );
        }

        if ($auction->status === 'scheduled') {
            $publishReady = ($auction->published_at === null || $auction->published_at->lte(now()))
                && ($auction->start_time === null || $auction->start_time->lte(now()));

            if (! $publishReady) {
                return $this->error(null, 'Auction is not ready to publish yet', 409);
            }

            $auction->update([
                'status' => 'active',
                'published_at' => now(),
            ]);

            return $this->success(
                $this->resourceArray(new AuctionResource($auction->fresh())),
                'Auction published successfully'
            );
        }

        return $this->error(null, 'Only draft or scheduled auctions can be published', 409);
    }

    /**
     * Wave Final (H5): approve a SELLER auction (admin only, POST
     * /v1/auctions/{id}/approve). Only a draft auction that
     * belongs to a seller (seller_id NOT NULL) can be approved:
     * anything else answers 409. The result mirrors publish():
     * 'active' when start_time has passed (published_at = now),
     * otherwise 'scheduled' with published_at = start_time so
     * the job publishes it when the time comes. Admin-created
     * auctions never go through this endpoint - they are created
     * active (or draft/scheduled) directly.
     */
    public function approveAuction($id)
    {
        $auction = Auction::findOrFail($id);

        if ($auction->seller_id === null || $auction->status !== 'draft') {
            return $this->error(null, 'Only draft seller auctions can be approved', 409);
        }

        if ($auction->start_time === null || $auction->start_time->lte(now())) {
            $auction->update([
                'status' => 'active',
                'published_at' => now(),
            ]);
        } else {
            $auction->update([
                'status' => 'scheduled',
                'published_at' => $auction->start_time,
            ]);
        }

        return $this->success(
            $this->resourceArray(new AuctionResource($auction->fresh()->load('seller'))),
            'Auction approved successfully'
        );
    }

    /**
     * Dashboard QA (B22): normalise a client-supplied
     * `existing_images[]` value to a stored path so it can be
     * matched against Auction::storedImagePaths(). Accepts a
     * stored path ('auctions/abc.jpg'), a public URL
     * ('http://host/storage/auctions/abc.jpg') or a
     * storage-prefixed path ('/storage/auctions/abc.jpg').
     * Anything that does not resolve to a stored-path shape is
     * returned as-is (and then ignored by the intersect in
     * update(), since it matches no current path).
     */
    private function normalizeStoredImagePath(string $value): string
    {
        $value = trim($value);

        // Full URL -> path part only (drops scheme, host, query).
        $path = parse_url($value, PHP_URL_PATH);

        if (is_string($path) && $path !== '') {
            $value = $path;
        }

        $value = ltrim($value, '/');

        // 'storage/auctions/abc.jpg' -> 'auctions/abc.jpg'.
        if (str_starts_with($value, 'storage/')) {
            $value = substr($value, strlen('storage/'));
        }

        return $value;
    }

    /**
     * Wave Final (H5): resolve the caller of an auction mutation
     * as either an admin (api guard, role admin) or a seller
     * (seller guard). Returns ['type' => 'admin'|'seller',
     * 'user' => User|Seller] or null when neither token is valid.
     * Client tokens never resolve here: clients cannot mutate
     * auctions (bidding is a separate endpoint with its own
     * guard).
     */
    private function resolveActor(Request $request): ?array
    {
        $admin = $request->user('api');

        if ($admin instanceof User && $admin->isAdmin()) {
            return ['type' => 'admin', 'user' => $admin];
        }

        $seller = $request->user('seller');

        // High fixes (H10): only an APPROVED seller resolves as
        // an actor. A pending / rejected / suspended seller's
        // tokens are revoked at reject/suspend time, and the
        // seller.approved middleware guards the /seller/* routes -
        // this is the third layer, so a stale token can never
        // mutate (or peek at drafts of) auctions through here.
        if ($seller instanceof Seller && $seller->status === 'approved') {
            return ['type' => 'seller', 'user' => $seller];
        }

        return null;
    }

    /**
     * Phase 1: thin controller. All bidding rules live in
     * BidService::placeBid() (transaction + row lock, see there).
     * Only verified Clients can reach this method (auth:site guard);
     * admins and anonymous callers get 401 from the middleware.
     */
    public function placeBid(Request $request, $auctionId)
    {
        $auction = Auction::find($auctionId);

        if (! $auction) {
            return $this->error(null, 'Auction not found', 404);
        }

        $validated = $request->validate([
            'bid_amount' => 'required|numeric|gt:0',
        ]);

        $client = $request->user('site') ?? $request->user();

        if (! $client instanceof Client) {
            return $this->error(null, 'Unauthenticated.', 401);
        }

        try {
            $service = app(BidService::class);
            $bid = $service->placeBid($auction, $client, (float) $validated['bid_amount']);
        } catch (BidException $e) {
            return $this->error(null, $e->getMessage(), $e->status());
        }

        // Phase 4: broadcast the new bid on the auction's private
        // channel. With BROADCAST_CONNECTION=log (default) this only
        // writes to the log; with Reverb enabled, subscribed clients
        // receive it live. $auction->fresh() so the broadcast carries
        // the updated current_price.
        //
        // High fixes (H6): ONE aggregated event, carrying the FINAL
        // bid (the manual bid, or the last auto-bid row when rounds
        // ran) and the round count - so bid_id/bid_amount always
        // match current_price. The HTTP response below still
        // returns the caller's own manual bid.
        // Round-2 fix: the fresh auction must carry bids_count —
        // AuctionResource only includes the key when the model was
        // loaded withCount('bids'), and without it the frontend
        // replaced the loaded auction (5 bids) with one that has
        // no bids_count at all, so the details page showed "0 bids"
        // right after a successful bid.
        $fresh = $auction->fresh()->loadCount('bids');

        broadcast(new BidPlaced($service->lastFinalBid ?? $bid, $fresh, $service->lastAutoBidRounds));

        return $this->success([
            'bid' => $this->resourceArray(new BidResource($bid)),
            'auction' => $this->resourceArray(new AuctionResource($fresh)),
        ], 'Bid placed successfully', 201);
    }
}
