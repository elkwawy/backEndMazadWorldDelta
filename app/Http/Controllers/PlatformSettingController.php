<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAutoBidTiersRequest;
use App\Http\Requests\UpdateCommissionRequest;
use App\Http\Requests\UpdateFraudThresholdsRequest;
use App\Models\PlatformSetting;
use App\Traits\HttpResponses;

/**
 * Wave 2-A (H4 + H1): admin platform settings.
 *
 * Every method here is SUPER-ADMIN-only: the constructor applies
 * auth:api + the super_admin gate (Wave Final - it was the plain
 * admin gate before, which let any staff admin rewrite the
 * commission model and the auto-bid tiers). The settings are read
 * live by OrderService (commission, at order creation) and
 * AutoBidService (tiers, at every bid), so a change here applies
 * immediately - it never rewrites orders that were already created.
 */
class PlatformSettingController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api');
        $this->middleware('super_admin');
    }

    public function index()
    {
        return $this->success($this->allSettings(), 'Settings retrieved successfully');
    }

    public function updateCommission(UpdateCommissionRequest $request)
    {
        $validated = $request->validated();

        PlatformSetting::set('commission_total_percent', $validated['commission_total_percent']);
        PlatformSetting::set('commission_buyer_percent', $validated['commission_buyer_percent']);
        PlatformSetting::set('commission_seller_percent', $validated['commission_seller_percent']);

        return $this->success($this->allSettings(), 'Commission settings updated successfully');
    }

    public function updateAutoBidTiers(UpdateAutoBidTiersRequest $request)
    {
        $validated = $request->validated();

        PlatformSetting::set('auto_bid_tiers', json_encode(array_values($validated['tiers'])));

        return $this->success($this->allSettings(), 'Auto-bid tiers updated successfully');
    }

    /**
     * Dashboard QA (B31): GET /v1/settings already RETURNS the
     * fraud thresholds, but there was no endpoint to edit them.
     * Super-admin only (same constructor gate as commission and
     * tiers). Only the keys provided are updated; the response is
     * the full settings array in the standard envelope.
     */
    public function updateFraudThresholds(UpdateFraudThresholdsRequest $request)
    {
        $validated = $request->validated();

        foreach ([
            'fraud_velocity_threshold',
            'fraud_velocity_window_minutes',
            'fraud_new_account_age_hours',
            'fraud_new_account_amount',
        ] as $key) {
            if (array_key_exists($key, $validated)) {
                PlatformSetting::set($key, $validated[$key]);
            }
        }

        return $this->success($this->allSettings(), 'Fraud thresholds updated successfully');
    }

    /**
     * All settings as a flat key => value array. The tiers are
     * returned decoded (array), the percents as stored strings.
     */
    private function allSettings(): array
    {
        $settings = PlatformSetting::pluck('value', 'key')->all();

        if (isset($settings['auto_bid_tiers']) && is_string($settings['auto_bid_tiers'])) {
            $decoded = json_decode($settings['auto_bid_tiers'], true);

            if (is_array($decoded)) {
                $settings['auto_bid_tiers'] = $decoded;
            }
        }

        return $settings;
    }
}
