<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of a Category.
 * NOTE: 'description' is deliberately NOT included — it is listed
 * in Category::$fillable but has no column in the categories table,
 * so it can never hold a value. (Pre-existing model/migration
 * mismatch, noted in the Phase 3 changelog.)
 * 'photo' is the accessor output (public URL, or "" when unset).
 */
class CategoryResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'photo' => $this->photo,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
