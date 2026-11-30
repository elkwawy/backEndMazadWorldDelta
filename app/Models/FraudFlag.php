<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wave Final (A6): one fraud-detection flag.
 *
 * A flag is a NOTE for admin review, never a block: the bid or
 * order that tripped the rule already succeeded, and flagging can
 * never fail it (see FraudDetectionService - every call site wraps
 * it in try/catch). `status` is the admin review state ('open' /
 * 'reviewed' / 'dismissed'); `reviewed_by` is the admin user's id.
 * `details` holds the rule's evidence as JSON (counts, amounts,
 * thresholds, ...).
 */
class FraudFlag extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'seller_id',
        'auction_id',
        'bid_id',
        'rule',
        'details',
        'status',
        'reviewed_by',
        'admin_note',
    ];

    protected $casts = [
        'details' => 'array',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class);
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(Bid::class);
    }

    // Dashboard QA (M14): the admin who reviewed the flag
    // (reviewed_by is a users FK, migration 000028). The old
    // reviewer() relation was deleted in the Low fixes (L8) as
    // unused - this restores it under the conventional name so
    // FraudFlagResource can expose the reviewer's NAME, not just
    // the raw id.
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
