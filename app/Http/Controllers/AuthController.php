<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    use HttpResponses;

    public function login(LoginRequest $request)
    {

        // Phase 2: one generic failure for both cases, so an attacker
        // cannot tell whether an email is registered. Previously the two
        // branches returned distinct messages ('User not found' /
        // 'Invalid password') and put the integer 422 in the message field.
        $user = User::where('email', $request->email)->first();
        if (!$user || !Hash::check($request->password, $user->password)) {
            return $this->error(null, 'Invalid credentials', 401);
        }

        // Low fixes (L16): the token carries the 'admin' ability
        // (see User::TOKEN_ABILITIES) - enforced by the
        // `ability:admin` middleware on the admin routes.
        $token = $user->createToken('Api Token of ' . $user->name, User::TOKEN_ABILITIES)->plainTextToken;

        return $this->success(['user' => $this->resourceArray(new UserResource($user)), 'token' => $token], 'Login successful', 200);
    }


    /**
     * Medium fixes (M25): null-check on the current access token.
     * With SPA cookie auth there is no currentAccessToken(), and
     * the old code called ->delete() on null (500). Logout is
     * still a success in that case - the session is what matters,
     * and there is no token to revoke.
     */
    public function logout()
    {
        request()->user()?->currentAccessToken()?->delete();

        return $this->success(null, 'you have been logged out');
    }

    /**
     * Medium fixes (M17): explicit "log out everywhere" for
     * admins - deletes ALL of the admin's tokens. Separate from
     * logout() on purpose (see SiteAuthController::logoutAll).
     */
    public function logoutAll()
    {
        request()->user()?->tokens()->delete();

        return $this->success(null, 'Logged out from all devices successfully');
    }

}
