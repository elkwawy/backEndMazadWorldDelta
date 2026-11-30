<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Wave 2-A (H4): platform settings as a key/value store.
 *
 * Keys seeded by migration 000014:
 *   - commission_total_percent  ("5")
 *   - commission_buyer_percent  ("2.5")
 *   - commission_seller_percent ("2.5")
 *   - auto_bid_tiers (JSON string, used by AutoBidService - H1)
 *
 * Values are stored as strings; callers cast to the type they need.
 * get() returns the stored value or the given default when the key
 * is missing, so a missing/empty settings row can never break order
 * creation or auto-bidding (both fall back to the approved defaults).
 */
class PlatformSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::where('key', $key)->first();

        return $setting ? $setting->value : $default;
    }

    public static function set(string $key, mixed $value): static
    {
        return static::updateOrCreate(
            ['key' => $key],
            ['value' => $value === null ? null : (string) $value]
        );
    }
}
