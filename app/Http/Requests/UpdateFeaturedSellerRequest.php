<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for updating a FeaturedSeller. */
class UpdateFeaturedSellerRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'status' => 'sometimes|boolean',
            'startcount' => 'sometimes|integer',
            'countReviews' => 'sometimes|integer',
            'image' => 'sometimes|nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ];
    }
}
