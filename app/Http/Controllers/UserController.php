<?php

namespace App\Http\Controllers;
// use Illuminate\Support\Facades\Validator;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Traits\HttpResponses;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\DB;



class UserController extends Controller
{
    use HttpResponses;

    public function __construct()
    {
        // Phase 0: user management is admin-only. index/showSingleUser are
        // no longer public (they previously dumped every user to anyone).
        // Wave Final (super admin): user management is OWNER-only now.
        // A staff admin ('admin') can no longer list, create, update
        // or delete users at all - only 'super_admin' may. The
        // constructor is the enforcement point (the v1/users route
        // group carries no middleware of its own).
        $this->middleware('auth:api');
        $this->middleware('super_admin');
    }



    public function index(Request $request)
    {
        return $this->successPaginated(
            User::orderBy('created_at', 'desc')->paginate($this->perPage($request)),
            UserResource::class,
            'Users found'
        );
    }


    /**
     * Medium fixes (M10): creation goes through StoreUserRequest
     * again (re-created - it was deleted in the C4 critical fix),
     * so the rules are the same strength as the update rules:
     * password minimum 8, confirmed. The old inline validation
     * had min:8 but no 'confirmed'.
     *
     * Round 2 fix 2: 'role' is taken from the validated input
     * when given ('admin' or 'super_admin'), defaulting to
     * 'admin' when omitted. Previously the role was never set
     * here, so a UI-sent role: super_admin was silently dropped
     * and every new user became a plain 'admin'.
     */
    public function create(StoreUserRequest $request)
    {
        $validated = $request->validated();

        // Test fixes: do NOT hash here. The User model's 'hashed'
        // cast hashes a plain password once on assignment (and leaves
        // an already-hashed value untouched); hashing here as well
        // would double-hash and the user could never log in.
        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => $validated['password'],
            'role' => $validated['role'] ?? 'admin',
        ]);

        return $this->success($this->resourceArray(new UserResource($user)), 'created successfully', 201);
    }


    /**
     * Show the form for editing the specified resource.
     */
    public function showSingleUser(string $id)
    {
        $user = User::findOrFail($id);

        return $this->success($this->resourceArray(new UserResource($user)), 'User found');
    }

    /**
     * Update the specified resource in storage.
     *
     * Wave Final (super admin): 'role' may be changed here
     * (admin <-> super_admin, validated by UpdateUserRequest).
     * Demoting the LAST super_admin is refused with 409: the
     * platform must always have at least one owner, otherwise
     * nobody could manage users or settings ever again.
     *
     * Medium fixes (M27): the guard runs inside a transaction
     * with lockForUpdate() on the super_admin rows AND on the
     * user being demoted - the old count-then-save could race:
     * two concurrent demotes of the last two super admins could
     * both read count 2, both pass, and leave zero owners.
     */
    public function updateUser(UpdateUserRequest $request, $id)
    {
        $validated = $request->validated();

        return DB::transaction(function () use ($validated, $id) {
            $user = User::where('id', $id)->lockForUpdate()->firstOrFail();

            if (isset($validated['name'])) {
                $user->name = $validated['name'];
            }
            if (isset($validated['email'])) {
                $user->email = $validated['email'];
            }
            if (!empty($validated['password'])) {
                // Plain value only: the model's 'hashed' cast hashes it
                // once on assignment (see create()).
                $user->password = $validated['password'];
            }
            if (isset($validated['role'])) {
                if ($user->isSuperAdmin()
                    && $validated['role'] !== 'super_admin'
                    && User::where('role', 'super_admin')->lockForUpdate()->count() <= 1
                ) {
                    return $this->error(null, 'Cannot demote the last super admin', 409);
                }

                $user->role = $validated['role'];
            }
            $user->save();

            return $this->success($this->resourceArray(new UserResource($user)), 'updated successfully');
        });
    }

    /**
     * Remove the specified resource from storage.
     *
     * Wave Final (super admin): deleting the LAST super_admin is
     * refused with 409, for the same reason as the demotion guard
     * in updateUser() - the platform must always keep at least
     * one owner. (A super admin deleting another super admin
     * while at least one remains is allowed.)
     *
     * Medium fixes (M27): same locked-transaction guard as the
     * demotion path (see there) - the count is read under a lock
     * so two concurrent deletes cannot both pass.
     */
    public function delete(string $id)
    {
        return DB::transaction(function () use ($id) {
            $user = User::where('id', $id)->lockForUpdate()->firstOrFail();

            if ($user->isSuperAdmin()
                && User::where('role', 'super_admin')->lockForUpdate()->count() <= 1
            ) {
                return $this->error(null, 'Cannot delete the last super admin', 409);
            }

            $user->delete();

            return $this->success(null, 'deleted successfully');
        });
    }
}
