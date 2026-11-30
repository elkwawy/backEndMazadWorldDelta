<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Wave Final (client management fix): admin updates a client.
 *
 * Only identity / verification fields may change here. `password`
 * and `otp` are PROHIBITED, not just ignored: an admin who tries
 * to set them gets a 422 instead of a silent no-op, so a password
 * reset can never happen by accident through this endpoint
 * (passwords change only through the OTP flow; OTPs are generated
 * only by the server). The email uniqueness check ignores the
 * client being updated.
 */
class UpdateClientRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'email' => [
                'sometimes',
                'email',
                'max:255',
                Rule::unique('clients', 'email')->ignore($this->route('id')),
            ],
            'is_verified' => 'sometimes|boolean',
            'password' => 'prohibited',
            'otp' => 'prohibited',
        ];
    }
}
