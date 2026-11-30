<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for creating a hero section. */
class StoreHeroSectionRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'logo' => 'required|string',
            'best_auctions' => 'required|array',
            'categories' => 'required|array',
            'navbar_links' => 'required|array',
            'contact_numbers' => 'required|array',
        ];
    }
}
