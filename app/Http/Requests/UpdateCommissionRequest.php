<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Wave 2-A (H4): admin updates the commission model.
 * All three percents are required, and buyer + seller must equal
 * the total (within 0.01, to absorb float rounding) - otherwise
 * the split would silently disagree with the total charged.
 */
class UpdateCommissionRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'commission_total_percent' => 'required|numeric|min:0|max:100',
            'commission_buyer_percent' => 'required|numeric|min:0|max:100',
            'commission_seller_percent' => 'required|numeric|min:0|max:100',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $data = $validator->validated();

            if (! isset($data['commission_total_percent'], $data['commission_buyer_percent'], $data['commission_seller_percent'])) {
                return;
            }

            $split = (float) $data['commission_buyer_percent'] + (float) $data['commission_seller_percent'];

            if (abs($split - (float) $data['commission_total_percent']) > 0.01) {
                $validator->errors()->add(
                    'commission_total_percent',
                    'The buyer and seller shares must add up to the total commission.'
                );
            }
        });
    }
}
