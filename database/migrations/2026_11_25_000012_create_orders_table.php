<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 2-A (E2) - Winner checkout: orders.
 *
 * One order per won auction (or per runner-up fallback, see
 * ExpireUnpaidOrders). The winner has 24 hours to pay (payment
 * deadline); payment itself is confirmed MANUALLY by an admin
 * (no payment gateway, no deposits table - H3/H8 are out of scope
 * for Wave 2-A). The commission columns are filled by OrderService
 * at creation time from the platform settings (H4).
 *
 * Risk: low. Brand-new table, no existing data touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('auction_id')->constrained('auctions')->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->decimal('amount', 10, 2);
            $table->decimal('commission_total', 10, 2)->default(0);
            $table->decimal('commission_buyer', 10, 2)->default(0);
            $table->decimal('commission_seller', 10, 2)->default(0);
            $table->string('status')->default('pending_payment');
            $table->timestamp('payment_deadline');
            $table->string('payment_reference')->nullable();
            $table->boolean('proof_submitted')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'payment_deadline']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
