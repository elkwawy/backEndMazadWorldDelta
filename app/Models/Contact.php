<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    use HasFactory;
      protected $fillable = [
        'name',
        'email',
        'message',
        'is_read' // إذا كنت تريد السماح بتعيينها أيضًا
    ];

    // Phase 3: is_read is a boolean column; without a cast it
    // serialises as 0/1.
    protected $casts = [
        'is_read' => 'boolean',
    ];
}
