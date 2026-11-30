<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeaturedSeller extends Model
{
    protected $table = 'Featured_Sellers';
    protected $fillable = [
        'name',
        'status',
        'startcount',
        'countReviews',
        // Phase 3: image column added by migration 2026_11_25_000005.
        'image',
    ];

    // Phase 3: status is a boolean column; without a cast it
    // serialises as 0/1.
    protected $casts = [
        'status' => 'boolean',
    ];

    public $timestamps = true;
}