<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Traits\HttpResponses;

/**
 * Round 2 fix 3: self-service profile for staff admins.
 *
 * PUT /v1/profile updates ONLY the authenticated user's own
 * record (name / email / password). It is open to any admin
 * token (staff 'admin' AND 'super_admin') - there is deliberately
 * NO super_admin gate here, because the whole point is that a
 * plain admin who cannot reach the Users page can still edit
 * their own profile. The 'role' field is never accepted (see
 * UpdateProfileRequest): a sent role is ignored.
 */
class ProfileController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        $this->middleware('auth:api');
        $this->middleware('admin');
    }

    public function update(UpdateProfileRequest $request)
    {
        $validated = $request->validated();
        $user = $request->user();

        if (isset($validated['name'])) {
            $user->name = $validated['name'];
        }
        if (isset($validated['email'])) {
            $user->email = $validated['email'];
        }
        if (!empty($validated['password'])) {
            // Plain value only: the model's 'hashed' cast hashes it
            // once on assignment (see UserController::create).
            $user->password = $validated['password'];
        }
        $user->save();

        return $this->success($this->resourceArray(new UserResource($user)), 'Profile updated successfully');
    }
}
