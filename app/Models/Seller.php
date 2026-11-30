<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Wave Final (H5): a seller account.
 *
 * Sellers authenticate through their own guard ('seller', Sanctum
 * token, see config/auth.php) - never through the admin ('api') or
 * client ('site') guards. A seller registers with status
 * 'pending'; an admin approves ('approved', verified_at = now),
 * rejects ('rejected') or suspends ('suspended') them. Only an
 * approved seller may create auctions, and those auctions always
 * start as 'draft' and need admin approval to go live.
 *
 * Passwords are hashed by the model's 'hashed' cast (Low
 * fixes, L9) - no controller calls Hash::make() for sellers
 * anymore, so a future write path cannot store a plaintext
 * password by forgetting it.
 * `status` and `verified_at` are mass-assignable on purpose: the
 * admin endpoints change them via update().
 */
class Seller extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Low fixes (L16): the abilities a freshly issued seller
     * token carries. Sellers are all-or-nothing by design (the
     * seller.approved gate already splits what a seller may do);
     * the ability exists so the API can prove the token is a
     * seller token at the middleware layer.
     */
    public const TOKEN_ABILITIES = ['seller'];

    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'business_name',
        'status',
        'verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        // Low fixes (L9): the 'hashed' cast (see Client) - the
        // password is hashed by the model, never by the
        // controller. SellerAuthController::register and the
        // password-reset flow now pass the plain value.
        'password' => 'hashed',
        'verified_at' => 'datetime',
    ];

    /**
     * The auctions this seller listed. Admin-created auctions have
     * seller_id NULL and do not belong to any seller.
     */
    public function auctions(): HasMany
    {
        return $this->hasMany(Auction::class);
    }
}
