<?php

namespace App\Http\Resources;

use App\Support\UploadDisk;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Phase 3: the single serialisation of a LatestNews item.
 * 'image' is stored as a path on the public disk (e.g. 'news/test.jpg');
 * the resource returns its public URL (null when no image was set),
 * mirroring ProductResource / FeaturedSellerResource. Returning the
 * raw path made dashboard thumbnails 404 (the browser resolved it
 * against the dashboard origin instead of the API host).
 * 'date' / 'published_at' are datetime casts.
 */
class LatestNewsResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'image' => UploadDisk::url($this->image),
            'title' => $this->title,
            'description' => $this->description,
            'date' => $this->date,
            'published_at' => $this->published_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
