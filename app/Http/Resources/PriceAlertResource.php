<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave Final (I2): the single serialisation of a price alert.
 * Only ever returned to the alert's own client (or an admin
 * listing - there is no admin endpoint for alerts in this wave).
 */
class PriceAlertResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'category_id' => $this->category_id,
            'keyword' => $this->keyword,
            'max_price' => $this->max_price,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('category') && $this->category) {
            $data['category'] = (new CategoryResource($this->category))->toArray($request);
        }

        return $data;
    }
}
