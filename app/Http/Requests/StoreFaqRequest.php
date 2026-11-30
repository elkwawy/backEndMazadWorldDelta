<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for creating a FAQ. */
class StoreFaqRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'question' => 'required|string|max:255',
            'answer' => 'required|string',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
