<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Phase 3: validation for updating a User (admin).
 * All fields are 'sometimes': the old update required name and
 * email on every call. The password is only changed when provided
 * (the model mutator hashes the plain value).
 *
 * Wave Final (super admin): 'role' is validated here - only the
 * two real roles exist ('admin' staff, 'super_admin' owner).
 * Round 2 fix 2: 'role' is now ALSO accepted on creation
 * (StoreUserRequest) - the old note claiming there was
 * deliberately NO role rule on creation is obsolete: the
 * missing rule silently dropped the UI's role and every new
 * user became a plain 'admin'.
 *
 * (Critical fix C4: the public POST /register route is deleted -
 * staff accounts are created only via UserController::create
 * under super_admin. StoreUserRequest itself was re-created in
 * the medium fixes (M10) for that endpoint.)
 */
class UpdateUserRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'sometimes|string|max:255',
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->route('id'))],
            'password' => 'sometimes|nullable|string|min:8',
            'role' => 'sometimes|in:admin,super_admin',
        ];
    }
}
