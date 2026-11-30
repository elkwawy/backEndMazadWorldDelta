<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave 2-A (E2): the single serialisation of an Order.
 * Relations are included only when the controller loaded them
 * (whenLoaded checks are done explicitly so the shape does not
 * depend on JsonResource's MissingValue filtering).
 * The commission breakdown (total / buyer / seller) is always
 * shown - it is part of what the winner pays / what the platform
 * records (H4).
 */
class OrderResource extends JsonResource
{
    public function toArray($request)
    {
        $data = [
            'id' => $this->id,
            'auction_id' => $this->auction_id,
            'client_id' => $this->client_id,
            'amount' => $this->amount,
            'commission_total' => $this->commission_total,
            'commission_buyer' => $this->commission_buyer,
            'commission_seller' => $this->commission_seller,
            // Medium fixes (M3): the percents this order was
            // created with (NULL on pre-M3 orders - their percents
            // were never recorded).
            'commission_total_percent' => $this->commission_total_percent,
            'commission_buyer_percent' => $this->commission_buyer_percent,
            'commission_seller_percent' => $this->commission_seller_percent,
            'status' => $this->status,
            'payment_deadline' => $this->payment_deadline,
            'payment_reference' => $this->payment_reference,
            'proof_submitted' => $this->proof_submitted,
            'paid_at' => $this->paid_at,
            'cancelled_at' => $this->cancelled_at,
            // Medium fixes (M16): when the order expired.
            'expired_at' => $this->expired_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($this->relationLoaded('auction') && $this->auction) {
            $data['auction'] = (new AuctionResource($this->auction))->toArray($request);
        }

        if ($this->relationLoaded('client') && $this->client) {
            $data['client'] = (new ClientResource($this->client))->toArray($request);
        }

        return $data;
    }
}
