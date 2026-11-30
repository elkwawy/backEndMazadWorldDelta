<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wave Final (I2): one smart price alert.
 *
 * A client asks to be told when an auction appears in a category
 * (optional) and/or matching a keyword (optional) at or below
 * `max_price`. At least one of category_id / keyword is required
 * (enforced in StorePriceAlertRequest). The CheckPriceAlerts job
 * (hourly) matches new active auctions against active alerts and
 * notifies the alert owner once per auction.
 */
class PriceAlert extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'category_id',
        'keyword',
        'max_price',
        'is_active',
    ];

    protected $casts = [
        'max_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
