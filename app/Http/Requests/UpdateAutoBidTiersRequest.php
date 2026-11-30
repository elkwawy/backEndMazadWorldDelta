<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Wave 2-A (H1/H4): admin updates the auto-bid increment tiers.
 * `tiers` is an ordered array of {max, step}: max is the highest
 * price the tier applies to (nullable = infinity, the catch-all),
 * step is the increment in that band (min 1). The tiers must be
 * ascending by max, and the LAST tier must be the unbounded one
 * (max null) - otherwise some price would have no tier and
 * AutoBidService would fall back to the defaults.
 */
class UpdateAutoBidTiersRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'tiers' => 'required|array|min:1',
            'tiers.*.max' => 'nullable|numeric|min:0',
            'tiers.*.step' => 'required|numeric|min:1',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $data = $validator->validated();
            $tiers = $data['tiers'] ?? null;

            if (! is_array($tiers) || $tiers === []) {
                return;
            }

            $last = end($tiers);

            if (($last['max'] ?? null) !== null) {
                $validator->errors()->add(
                    'tiers',
                    'The last tier must have a null max (the catch-all tier for any price).'
                );

                return;
            }

            $previousMax = null;

            foreach ($tiers as $index => $tier) {
                $max = $tier['max'] ?? null;

                if ($max === null) {
                    // Only the last tier may be unbounded.
                    if ($index !== array_key_last($tiers)) {
                        $validator->errors()->add(
                            'tiers',
                            'Only the last tier may have a null max.'
                        );
                    }

                    continue;
                }

                if ($previousMax !== null && (float) $max <= (float) $previousMax) {
                    $validator->errors()->add(
                        'tiers',
                        'The tiers must be ascending by max.'
                    );

                    return;
                }

                $previousMax = $max;
            }
        });
    }
}
