<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wave Final (H5): the single serialisation of a Seller.
 * Password is never exposed (it is also in Seller::$hidden).
 * The email IS shown here: this resource is only ever returned
 * to the seller themselves (me / register / login) or to an admin
 * - never in a public auction response (AuctionResource shows
 * only id / name / business_name for the seller).
 */
class SellerResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'business_name' => $this->business_name,
            'status' => $this->status,
            'verified_at' => $this->verified_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
