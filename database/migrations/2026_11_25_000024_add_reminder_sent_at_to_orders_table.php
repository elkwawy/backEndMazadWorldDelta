<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * High fixes (H8): payment-deadline reminder deduplication.
 *
 * RemindPaymentDeadline runs hourly and notifies the winner of
 * any pending order whose deadline is within one hour. The job
 * must never send the same reminder twice, so the order records
 * when it was reminded (NULL = never reminded).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('reminder_sent_at')->nullable()->after('payment_deadline');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('reminder_sent_at');
        });
    }
};
