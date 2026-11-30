<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: validation for updating a hero section. The old update
 * required every field again (no partial update); fields are
 * 'sometimes' now.
 */
class UpdateHeroSectionRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'logo' => 'sometimes|string',
            'best_auctions' => 'sometimes|array',
            'categories' => 'sometimes|array',
            'navbar_links' => 'sometimes|array',
            'contact_numbers' => 'sometimes|array',
        ];
    }
}
