<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Phase 3: validation for updating a LatestNews item. */
class UpdateLatestNewsRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'image' => 'sometimes|nullable|string|max:255',
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'date' => 'sometimes|nullable|date',
            'published_at' => 'sometimes|nullable|date',
        ];
    }
}
