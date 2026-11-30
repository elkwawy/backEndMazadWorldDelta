<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: validation for creating a FeaturedSeller.
 * 'image' is new in Phase 3 (stored via FileUploadService; the
 * column is added by migration 2026_11_25_000005).
 */
class StoreFeaturedSellerRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'status' => 'required|boolean',
            'startcount' => 'required|integer',
            'countReviews' => 'required|integer',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ];
    }
}
