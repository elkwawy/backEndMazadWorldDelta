<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wave 2-A (H1): one auto-bid row = one client + one auction + a
 * maximum amount the system may bid up to on their behalf.
 * Unique per (client_id, auction_id) - see the migration.
 * is_active lets a client pause an auto-bid without deleting it
 * (the endpoints currently delete the row instead; the flag exists
 * so a future "pause" does not need a migration).
 */
class AutoBid extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'auction_id',
        'max_amount',
        'is_active',
    ];

    protected $casts = [
        'max_amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }
}
