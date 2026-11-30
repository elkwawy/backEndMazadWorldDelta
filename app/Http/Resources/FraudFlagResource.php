<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave Final (A6): the single serialisation of a fraud flag.
 * Relations are included only when the controller loaded them.
 * The `details` JSON is shown as-is - it is rule evidence
 * (counts, amounts), never a secret.
 */
class FraudFlagResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'seller_id' => $this->seller_id,
            'auction_id' => $this->auction_id,
            'bid_id' => $this->bid_id,
            'rule' => $this->rule,
            'details' => $this->details,
            'status' => $this->status,
            'reviewed_by' => $this->reviewed_by,
            // Dashboard QA (M14): the reviewer's NAME (null when
            // unreviewed, or when the reviewer was deleted). The
            // raw `reviewed_by` id above is kept unchanged. The
            // relation is eager-loaded by the controller for lists;
            // a single-flag response lazy-loads it (one query).
            'reviewed_by_name' => $this->reviewedBy?->name,
            'admin_note' => $this->admin_note,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('client') && $this->client) {
            $data['client'] = (new ClientResource($this->client))->toArray($request);
        }

        if ($this->relationLoaded('auction') && $this->auction) {
            $data['auction'] = (new AuctionResource($this->auction))->toArray($request);
        }

        return $data;
    }
}
