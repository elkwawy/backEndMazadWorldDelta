<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Faq extends Model
{
    use HasFactory;

    protected $fillable = ['question', 'answer', 'is_active'];

    // Phase 3: is_active is a boolean column; without a cast it
    // serialises as 0/1.
    protected $casts = [
        'is_active' => 'boolean',
    ];
}
