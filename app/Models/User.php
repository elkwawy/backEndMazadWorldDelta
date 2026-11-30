<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;


class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        // Phase 0: minimal role gate. Every existing user keeps role 'admin'
        // (migration default), so this is backward compatible. Only 'admin'
        // exists for now; other roles are a later decision, not added here.
        'role',
    ];

    /**
     * Low fixes (L16): the abilities a freshly issued admin
     * token carries. Admin tokens are all-or-nothing by design
     * (the role gates - admin / super_admin - already split
     * what an admin may do); the ability exists so the API can
     * prove the token is an admin token at the middleware layer
     * instead of trusting the guard alone.
     */
    public const TOKEN_ABILITIES = ['admin'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Test fixes: the model default for `role` mirrors the database
     * default ('admin', migration 000001). Without it a freshly
     * created User instance reports role NULL in PHP even though the
     * row in the database has 'admin' - the in-memory model is never
     * refreshed with the DB default. This also keeps UserResource
     * consistent right after creation.
     */
    protected $attributes = [
        'role' => 'admin',
    ];

    /**
     * Test fixes: the old setPasswordAttribute() mutator hashed EVERY
     * value unconditionally, so a pre-hashed password (the factory's
     * bcrypt string, or a test doing Hash::make() first) was hashed
     * AGAIN and the user could never log in - the original double-hash
     * bug from the analysis, surviving in the model after Phase 0
     * removed it from the controller. The 'hashed' cast replaces it:
     * it hashes plain values once and leaves already-hashed values
     * untouched (Hash::isHashed check inside the cast).
     */

    /**
     * Phase 0 minimal role gate: a user is an admin when role is 'admin'.
     * Used by App\Http\Middleware\EnsureAdmin.
     *
     * Wave Final (super admin): 'admin' now means EITHER role -
     * staff admins ('admin') AND platform owners ('super_admin')
     * both pass the 'admin' gate, so every operational endpoint
     * that was admin-only stays exactly as open as before. The
     * difference between the roles lives one level up: user
     * management and platform settings require 'super_admin'
     * (EnsureSuperAdmin), and isSuperAdmin() is the check for that.
     */
    public function isAdmin(): bool
    {
        return in_array($this->role, ['admin', 'super_admin'], true);
    }

    /**
     * Wave Final (super admin): a platform owner. Only super
     * admins may manage users (v1/users/*) and platform settings
     * (v1/settings/*), and only they may promote/demote other
     * users. Every existing user keeps role 'admin' (the column
     * default), so nobody gains owner rights by the migration -
     * the first super admin must be promoted explicitly with
     * `php artisan user:promote owner@email` on staging.
     */
    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'role' => 'string',
    ];

}
