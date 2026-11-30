<?php

namespace App\Http\Resources;

use App\Support\UploadDisk;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of a Product.
 * 'image' is stored as a path on the public disk; the resource
 * returns its public URL (null when no image was uploaded).
 */
class ProductResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'price' => $this->price,
            'stock' => $this->stock,
            'image' => UploadDisk::url($this->image),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
