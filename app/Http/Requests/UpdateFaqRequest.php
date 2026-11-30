<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: validation for updating a FAQ. The old update had no
 * validation at all and mass-assigned $request->all().
 */
class UpdateFaqRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'question' => 'sometimes|string|max:255',
            'answer' => 'sometimes|string',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
