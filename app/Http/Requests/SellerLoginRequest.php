<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave Final (H5): seller login.
 *
 * No minimum length on the password here (same pattern as the
 * client login): a login attempt must be able to fail with the
 * unified 401 'Invalid credentials' for any wrong password,
 * including a short one. The status checks (rejected /
 * suspended -> 403, pending -> may log in) live in
 * SellerAuthController, after the password check, so the account
 * state is never leaked to someone who does not know the
 * password.
 */
class SellerLoginRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'email' => 'required|email',
            'password' => 'required|string',
        ];
    }
}
