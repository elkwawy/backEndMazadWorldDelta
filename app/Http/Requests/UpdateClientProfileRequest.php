<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave Final (client management fix): a client updates their own
 * profile (PATCH /site/me).
 *
 * Only the display name may change here. `email` is PROHIBITED:
 * the email is the login identity AND the OTP identity - changing
 * it here would let an account be hijacked onto a new address
 * without any verification, and would orphan the OTP flow. A
 * client who needs a different email must contact an admin, who
 * changes it through the admin endpoint (UpdateClientRequest)
 * after verifying the request out-of-band. `password` is
 * prohibited for the same reason (passwords change only through
 * the OTP flow).
 */
class UpdateClientProfileRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'email' => 'prohibited',
            'password' => 'prohibited',
        ];
    }
}
