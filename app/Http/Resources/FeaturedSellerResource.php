<?php

namespace App\Http\Resources;

use App\Support\UploadDisk;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of a FeaturedSeller.
 * 'image' is stored as a path on the public disk (new in Phase 3);
 * the resource returns its public URL (null when no image).
 */
class FeaturedSellerResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'startcount' => $this->startcount,
            'countReviews' => $this->countReviews,
            'image' => UploadDisk::url($this->image),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
