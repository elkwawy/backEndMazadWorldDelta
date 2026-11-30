<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Medium fixes (M6) - fraud-detection thresholds as platform
 * settings.
 *
 * The thresholds were hard-coded in FraudDetectionService (10
 * bids / 5 minutes, account younger than 24h, amount over 5000).
 * They now live in platform_settings with the current values as
 * defaults, so an admin can tune them without a deploy (same
 * pattern as the commission percents and the auto-bid tiers).
 * FraudDetectionService reads them via PlatformSetting::get()
 * with the same defaults as fallback, so a missing row can never
 * break flagging.
 *
 * Risk: low. Additive seed rows only (updateOrInsert, so
 * re-running is safe). Rollback deletes the four keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([
            ['fraud_velocity_threshold', '10'],
            ['fraud_velocity_window_minutes', '5'],
            ['fraud_new_account_age_hours', '24'],
            ['fraud_new_account_amount', '5000'],
        ] as [$key, $value]) {
            DB::table('platform_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'created_at' => $now, 'updated_at' => $now]
            );
        }
    }

    public function down(): void
    {
        DB::table('platform_settings')->whereIn('key', [
            'fraud_velocity_threshold',
            'fraud_velocity_window_minutes',
            'fraud_new_account_age_hours',
            'fraud_new_account_amount',
        ])->delete();
    }
};
