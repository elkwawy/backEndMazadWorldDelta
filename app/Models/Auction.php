<?php

namespace App\Models;

use App\Support\UploadDisk;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;


class Auction extends Model
{
    use HasFactory;

    protected $fillable = [
        'title', 'description', 'images', 'starting_price', 'current_price', 'category_id', 'start_time', 'end_time', 'paymentLink',
        // Phase 1: auction lifecycle + winner.
        'status', 'winner_id',
        // Wave 1 (H2): anti-sniping (soft close).
        'anti_sniping_enabled', 'extend_minutes', 'total_extended_minutes',
        // Wave 2-A (E6): reserve price (nullable = no reserve).
        'reserve_price',
        // Wave Final (H5): the seller who listed the auction
        // (NULL = admin-created auction).
        'seller_id',
        // Wave Final (A5): when a scheduled auction should go live.
        'published_at',
    ];

    protected $casts = [
        'starting_price' => 'decimal:2',
        'current_price' => 'decimal:2',
        // Wave 2-A (E6).
        'reserve_price' => 'decimal:2',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        // Wave 1 (H2).
        'anti_sniping_enabled' => 'boolean',
        'extend_minutes' => 'integer',
        'total_extended_minutes' => 'integer',
        // Wave Final (A5): scheduled publish time.
        'published_at' => 'datetime',
        // Medium fixes (M13): images are a real JSON array now
        // (migration 000030 converted the old comma-separated
        // strings). The accessor below still maps the stored
        // paths to public URLs, so the API shape is unchanged.
        'images' => 'array',
    ];

    protected function images(): Attribute
    {
        return Attribute::make(
            // The get callback receives the RAW column value (the
            // JSON string), not the cast array - see
            // HasAttributes::mutateAttributeMarkedAttribute. Decode
            // it here (with a legacy comma-separated fallback for
            // a row the migration never converted), then map each
            // stored path to its public URL. A NULL column reads
            // as []. The API shape is unchanged: an array of URLs.
            get: function ($value) {
                $paths = [];

                if (is_array($value)) {
                    $paths = $value;
                } elseif (is_string($value) && $value !== '') {
                    $decoded = json_decode($value, true);
                    $paths = is_array($decoded)
                        ? $decoded
                        : array_filter(array_map('trim', explode(',', $value)));
                }

                return collect($paths)
                    ->map(fn ($image) => UploadDisk::url($image))
                    ->toArray();
            }
        );
    }

    /**
     * Medium fixes (M13): the STORED image paths (not URLs), for
     * the code that deletes files or snapshots the first image
     * (AuctionController, BidService, AutoBidService). Reads the
     * raw column value and decodes it - with a legacy
     * comma-separated fallback, so a row the migration never
     * converted (or a staging DB that skipped it) still works.
     *
     * @return string[]
     */
    public function storedImagePaths(): array
    {
        $raw = $this->getRawOriginal('images');

        if (is_array($raw)) {
            return array_values(array_filter($raw));
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                return array_values(array_filter($decoded));
            }

            return array_values(array_filter(array_map('trim', explode(',', $raw))));
        }

        return [];
    }

    /**
     * Low fixes (L8): the price in force - current_price, or
     * starting_price when the auction has no bids yet. NULL
     * only when BOTH are NULL (legacy rows; starting_price is
     * NOT NULL after the Medium-fixes backfill). Callers that
     * need the M21 "NULL prices count as 0" rule use
     * (float) ($auction->effectivePrice() ?? 0). This is the
     * single place for the rule that used to be inlined in 9
     * places (BidService, AutoBidService, RecommendationController,
     * CheckPriceAlerts, StoreAutoBidRequest, the notifications).
     */
    public function effectivePrice(): ?float
    {
        /** @var numeric-string|null $price both columns are
         *  nullable decimals, so the value is a numeric string
         *  or null (never a float - the decimal:2 cast). */
        $price = $this->current_price ?? $this->starting_price;

        return $price === null ? null : (float) $price;
    }

    /**
     * Low fixes (L8): the FIRST stored image path (not a URL),
     * for the code that snapshots it onto a Bid row. Same
     * source as storedImagePaths(), one element only.
     */
    public function firstImage(): ?string
    {
        return $this->storedImagePaths()[0] ?? null;
    }

    /**
     * Low fixes (L8): the highest-bid query with the project's
     * tiebreak (max bid_value, then earliest bid - created_at,
     * then id). One place for the ordering that used to be
     * inlined in BidService, CloseExpiredAuctions,
     * ExpireUnpaidOrders and BidController::destroy. Chain
     * further conditions (e.g. whereNotNull('client_id')) before
     * ->first() as each call site needs.
     */
    public function highestBidQuery(): HasMany
    {
        return $this->bids()
            ->orderByDesc('bid_value')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function bids(): HasMany
    {
        return $this->hasMany(Bid::class);
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'winner_id');
    }

    // Wave 1 (E4): watchlist rows for this auction, and the clients
    // watching it (through the watchlists pivot table).
    public function watchlists(): HasMany
    {
        return $this->hasMany(Watchlist::class);
    }

    // Wave 2-A (E2): orders created when this auction is won.
    // (Low fixes L8 first deleted this, but it IS used - via
    // the relation NAME as a string: orWhereHas('orders') in
    // ClientBidController and relationLoaded('orders') in
    // BidResource. A grep for ->orders() misses string usages,
    // so it was restored. watchedBy() / autoBids() below were
    // the only ones truly unused.)
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    // Low fixes (L8): watchedBy() / autoBids() were deleted -
    // zero callers anywhere (verified by grep, including string
    // usages in with()/whereHas()/relationLoaded()), and
    // watchlists() above is the relation the code actually uses.

    // Wave Final (H5): the seller who listed this auction (NULL
    // for admin-created auctions).
    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
