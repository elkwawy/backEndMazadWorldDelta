<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Client extends Authenticatable
{
    // Wave 1 (E1): Notifiable enables $client->notify(...) /
    // $client->notifications (database channel, notifications table).
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Low fixes (L16): the abilities a freshly issued client
     * token carries. One ability per feature area, enforced by
     * the `ability:` middleware on the write endpoints (see
     * routes/api.php):
     *   - 'read'     : all /site GET reads;
     *   - 'bid'      : place a bid;
     *   - 'watch'    : watchlist add/remove;
     *   - 'order'    : confirm payment on an order;
     *   - 'auto-bid' : auto-bid create/delete;
     *   - 'alert'    : price-alert create/delete;
     *   - 'notify'   : mark notifications read;
     *   - 'profile'  : update the own profile (PATCH /site/me).
     * A token without an ability gets 403 on that endpoint
     * (MissingAbilityException -> the 403 envelope).
     */
    public const TOKEN_ABILITIES = ['read', 'bid', 'watch', 'order', 'auto-bid', 'alert', 'notify', 'profile'];

    // Low fixes (L9): otp / is_verified / otp_expires_at /
    // otp_attempts / otp_resent_at / otp_resend_count /
    // otp_resend_window_at are NO LONGER mass-assignable.
    // They are internal server state, set only through
    // forceFill() in SiteAuthController (register / verify /
    // resend) and ClientManagementController (admin update).
    // Before this, any future Client::create($validated) could
    // have granted verification or an OTP straight from user
    // input. Factories are unaffected (they run unguarded).
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Phase 0: the OTP must never leak in API responses (getAllClients,
        // login, verify responses all serialize the model).
        'otp',
    ];

    protected $casts = [
        // Low fixes (L9): the 'hashed' cast hashes plain values
        // once and leaves already-hashed values untouched, so no
        // controller has to remember Hash::make() anymore - and a
        // future write path that forgets it can no longer store a
        // plaintext password. Same pattern as User (test fixes).
        'password' => 'hashed',
        'is_verified' => 'boolean',
        'otp_expires_at' => 'datetime',
        'otp_attempts' => 'integer',
        // High fixes (H11).
        'otp_resent_at' => 'datetime',
        'otp_resend_count' => 'integer',
        'otp_resend_window_at' => 'datetime',
    ];

    // Wave 1 (E4): auctions this client watches.
    public function watchlists(): HasMany
    {
        return $this->hasMany(Watchlist::class);
    }

    // Wave 1 (E3): bids placed by this client.
    public function bids(): HasMany
    {
        return $this->hasMany(Bid::class);
    }

    // Wave 2-A (E2): orders of auctions this client won (or was
    // offered as runner-up).
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    // Wave 2-A (H1): auto-bids set by this client.
    public function autoBids(): HasMany
    {
        return $this->hasMany(AutoBid::class);
    }

    // Wave Final (I2): smart price alerts set by this client.
    public function priceAlerts(): HasMany
    {
        return $this->hasMany(PriceAlert::class);
    }
}
