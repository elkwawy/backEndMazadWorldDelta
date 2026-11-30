<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'price', 'stock', 'image'];

    // Phase 3: price is decimal(10,2) and stock an integer in the
    // database; without casts they serialise as strings/floats.
    protected $casts = [
        'price' => 'decimal:2',
        'stock' => 'integer',
    ];

}
