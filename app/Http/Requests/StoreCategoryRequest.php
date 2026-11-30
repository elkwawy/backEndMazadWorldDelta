<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for creating a category. */
class StoreCategoryRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'photo' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
        ];
    }
}
