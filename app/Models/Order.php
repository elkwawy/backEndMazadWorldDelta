<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Wave 2-A (E2): one order per won auction.
 *
 * Statuses: 'pending_payment' (created at close, 24h deadline),
 * 'paid' (admin confirmed the manual payment), 'cancelled' (admin
 * cancelled it), 'expired' (deadline passed without payment - see
 * ExpireUnpaidOrders, which may then offer the auction to the
 * runner-up with a fresh order). The commission columns are filled
 * by OrderService at creation time from the platform settings (H4).
 * There is NO payment gateway and NO payments table in Wave 2-A
 * (H3 is out of scope): payment is confirmed manually by an admin
 * after the client submits a payment reference.
 */
class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'auction_id',
        'client_id',
        'amount',
        'commission_total',
        'commission_buyer',
        'commission_seller',
        // Medium fixes (M3): the percents used for THIS order,
        // stored at creation time (runner-up orders reuse the
        // original order's percents - see OrderService).
        'commission_total_percent',
        'commission_buyer_percent',
        'commission_seller_percent',
        'status',
        'payment_deadline',
        // High fixes (H8): when the payment-deadline reminder was
        // sent (NULL = never) - RemindPaymentDeadline dedupes on it.
        'reminder_sent_at',
        'payment_reference',
        'proof_submitted',
        'paid_at',
        'cancelled_at',
        // Medium fixes (M16): when the order expired (NULL while
        // still payable) - set by ExpireUnpaidOrders.
        'expired_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'commission_total' => 'decimal:2',
        'commission_buyer' => 'decimal:2',
        'commission_seller' => 'decimal:2',
        // Medium fixes (M3).
        'commission_total_percent' => 'decimal:2',
        'commission_buyer_percent' => 'decimal:2',
        'commission_seller_percent' => 'decimal:2',
        'payment_deadline' => 'datetime',
        // High fixes (H8).
        'reminder_sent_at' => 'datetime',
        'proof_submitted' => 'boolean',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
        // Medium fixes (M16).
        'expired_at' => 'datetime',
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
