<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Medium fixes (M10) - validation for creating a User (admin).
 *
 * Re-created: the class was deleted in the C4 critical fix along
 * with the public POST /register route, and UserController::create
 * fell back to a weaker inline validation (min:8, no 'confirmed').
 * Creation now goes through this request again, so the rules are
 * the same strength as the update rules (UpdateUserRequest):
 * password minimum 8, confirmed.
 *
 * A new user is created with the requested role when one is
 * given ('admin' staff or 'super_admin' owner), defaulting to
 * 'admin' when omitted (the users.role column default). The
 * route itself is super_admin-only, so only an existing owner
 * can create another owner. Promotion of an existing user to
 * super_admin is also possible via update (UpdateUserRequest)
 * or via `php artisan user:promote`.
 *
 * Round 2 fix 2: this request previously had deliberately NO
 * role rule, and UserController::create never set 'role', so
 * every user created from the dashboard silently became a
 * plain 'admin' even when the UI sent role: super_admin -
 * validated() stripped it. The rule below fixes that.
 */
class StoreUserRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            // Round 2 fix 2: 'role' is accepted on creation now
            // (see the class docblock) - without it, validated()
            // stripped the UI's role and every new user silently
            // became a plain 'admin'.
            'role' => 'sometimes|in:admin,super_admin',
        ];
    }
}
