<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/** Phase 3: the single serialisation of a hero_sections row. */
class HeroSectionResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'logo' => $this->logo,
            'best_auctions' => $this->best_auctions,
            'categories' => $this->categories,
            'navbar_links' => $this->navbar_links,
            'contact_numbers' => $this->contact_numbers,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
