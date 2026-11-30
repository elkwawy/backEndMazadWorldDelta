<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Medium fixes (M3 + M16, orders part).
 *
 * M3 - the commission percents used for an order are stored ON
 * the order (commission_total_percent / commission_buyer_percent
 * / commission_seller_percent), so a runner-up order reuses the
 * ORIGINAL order's percents instead of the live settings (see
 * OrderService::createOrderForWinner). Existing orders keep NULL
 * here - their percents were never recorded, and inventing them
 * would rewrite history. A NULL percent falls back to the live
 * settings when a runner-up order is built from such an order.
 *
 * M16 - `expired_at` records when an order expired (filled by
 * ExpireUnpaidOrders; NULL while the order is still payable).
 * The analytics "payment completion" math and the admin list can
 * now use it instead of inferring from status alone.
 *
 * Risk: low. Additive nullable columns; no data rewritten.
 * Rollback drops the four columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('commission_total_percent', 5, 2)->nullable()->after('commission_seller');
            $table->decimal('commission_buyer_percent', 5, 2)->nullable()->after('commission_total_percent');
            $table->decimal('commission_seller_percent', 5, 2)->nullable()->after('commission_buyer_percent');
            $table->timestamp('expired_at')->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'commission_total_percent',
                'commission_buyer_percent',
                'commission_seller_percent',
                'expired_at',
            ]);
        });
    }
};
