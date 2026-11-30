<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave 2-A (H1): the single serialisation of an AutoBid.
 * The auction relation is included only when the controller
 * loaded it (the client's own list loads it; the store/update
 * response does not need to).
 */
class AutoBidResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'auction_id' => $this->auction_id,
            'max_amount' => $this->max_amount,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('auction') && $this->auction) {
            $data['auction'] = (new AuctionResource($this->auction))->toArray($request);
        }

        return $data;
    }
}
