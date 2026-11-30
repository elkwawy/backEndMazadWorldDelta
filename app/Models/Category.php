<?php

namespace App\Models;

use App\Support\UploadDisk;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;

class Category extends Model
{
    // Phase 3: HasApiTokens removed — a Category never authenticates;
    // the trait was dead weight copied from the User model.
    use HasFactory;

    // Medium fixes (M14): 'description' was listed here but the
    // categories table has no such column (id / name / photo /
    // timestamps only) - mass-assigning it silently did nothing,
    // and it suggested an API field that does not exist. All other
    // models' $fillable were audited against their tables in the
    // same pass and match (see the changelog).
    protected $fillable = [
        'name', 'photo'
    ];

    protected function photo(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value ? UploadDisk::url($value) : "",
        );
    }
}
