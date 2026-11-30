<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Round 2 fix 3: self-service profile for staff admins.
 *
 * A plain admin cannot reach the Users page at all (the
 * v1/users/* routes are super_admin-only), so they had NO way
 * to edit their own name/email/password. PUT /v1/profile lets
 * the authenticated user update ONLY their own record.
 *
 * - name / email are optional; email must stay unique across
 *   users, ignoring the caller's own row.
 * - Changing the password requires the current password
 *   (checked with Hash::check, else 422) and a confirmation.
 * - 'role' is NEVER accepted here: there is no role rule, so
 *   validated() strips it and a sent role is ignored - a staff
 *   admin cannot promote themselves to super_admin.
 */
class UpdateProfileRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->id)],
            'current_password' => 'required_with:password|string',
            'password' => 'sometimes|string|min:8|confirmed',
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if ($this->filled('password') && $this->filled('current_password')) {
                $user = $this->user();

                if (!$user || !Hash::check($this->input('current_password'), $user->password)) {
                    $validator->errors()->add('current_password', 'The current password is incorrect.');
                }
            }
        });
    }
}
