<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave 1 (E1): the single serialisation of a database Notification.
 * `type` is the short type stored in the notification payload
 * ('outbid' / 'won' / 'lost' / 'ending_soon'); `data` is the full
 * payload (auction_id, auction_title, bid_amount / end_time).
 */
class NotificationResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'type' => $this->data['type'] ?? class_basename($this->type),
            'data' => $this->data,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
