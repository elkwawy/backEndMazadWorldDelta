<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for creating a LatestNews item. */
class StoreLatestNewsRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'image' => 'nullable|string|max:255',
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'date' => 'nullable|date',
            'published_at' => 'nullable|date',
        ];
    }
}
