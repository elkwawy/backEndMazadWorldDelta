<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Dashboard QA (B31): super-admin updates of the fraud-detection
 * thresholds (seeded by migration 000029, read live by
 * FraudDetectionService via PlatformSetting::get() with the same
 * defaults as fallback).
 *
 * All four keys are optional - only the keys provided are updated.
 * Each is a positive integer (the seed values are all integers:
 * 10 bids / 5 minutes / 24 hours / 5000 amount, and the service
 * casts them to int/float when reading, so an integer value is
 * always valid input).
 */
class UpdateFraudThresholdsRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'fraud_velocity_threshold' => 'sometimes|integer|min:1',
            'fraud_velocity_window_minutes' => 'sometimes|integer|min:1',
            'fraud_new_account_age_hours' => 'sometimes|integer|min:1',
            'fraud_new_account_amount' => 'sometimes|integer|min:1',
        ];
    }
}
