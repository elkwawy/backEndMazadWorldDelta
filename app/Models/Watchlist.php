<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wave 1 (E4): one watchlist row = one client watching one auction.
 * Unique per (client_id, auction_id) - see the migration.
 */
class Watchlist extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'auction_id',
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
