<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Bid extends Model
{
    use HasFactory;

    protected $fillable = [
        // Phase 1: the bid belongs to an auction and a bidder.
        'auction_id',
        'client_id',
        // High fixes (H6): auto-bid rows are marked so the admin
        // list, the API and the fraud rules can tell them apart
        // from manual bids. Set only by AutoBidService.
        'is_auto_bid',
        // Bidder identity (server-side snapshot from the Client;
        // kept for the admin list view, not trusted input).
        'name',
        'email',
        'phone',
        'bid_value',
        'payment_method',

        // Product snapshot at bid time (filled by BidService from the
        // auction; legacy columns, nullable since Phase 1).
        'product_title',
        'product_image_url',
        'product_price',

        // الحقول العامة
        'is_read',
    ];

    protected $casts = [
        'bid_value' => 'decimal:2',
        'product_price' => 'decimal:2',
        'is_read' => 'boolean',
        // High fixes (H6).
        'is_auto_bid' => 'boolean',
    ];

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
