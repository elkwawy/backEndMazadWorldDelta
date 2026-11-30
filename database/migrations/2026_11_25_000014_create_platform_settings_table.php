<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave 2-A (H4) - Platform settings (key/value store).
 *
 * Holds the commission model and the auto-bid increment tiers
 * (H1), so an admin can change them without a code deploy.
 * Defaults are seeded here, in up(), to the values approved by
 * the user on 2026-11-25:
 *   - commission_total_percent = 5   (5% total)
 *   - commission_buyer_percent = 2.5 (buyer pays half)
 *   - commission_seller_percent = 2.5 (seller pays half)
 *   - auto_bid_tiers = [{"max":999.99,"step":10},
 *                       {"max":9999.99,"step":50},
 *                       {"max":null,"step":100}]
 *
 * Risk: low. Brand-new table; the seed uses insertOrIgnore-style
 * safety (firstOrCreate per key is not available in a migration
 * without the model, so plain inserts run only on fresh creates -
 * the table does not exist before this migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('platform_settings')->insert([
            ['key' => 'commission_total_percent', 'value' => '5', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'commission_buyer_percent', 'value' => '2.5', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'commission_seller_percent', 'value' => '2.5', 'created_at' => $now, 'updated_at' => $now],
            [
                'key' => 'auto_bid_tiers',
                'value' => json_encode([
                    ['max' => 999.99, 'step' => 10],
                    ['max' => 9999.99, 'step' => 50],
                    ['max' => null, 'step' => 100],
                ]),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
