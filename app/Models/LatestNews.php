<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LatestNews extends Model
{
    use HasFactory;

    protected $fillable = [
        'image',
        'title',
        'description',
        'date',
        'published_at'
    ];

    // Phase 3: date / published_at are timestamp columns; without
    // casts they serialise as plain strings.
    protected $casts = [
        'date' => 'datetime',
        'published_at' => 'datetime',
    ];
}