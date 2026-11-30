<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: validation for creating an auction.
 * NOTE: the old inline rules had 'category_id' twice — the first
 * ('required|integer|exists:users,id') was silently overwritten by
 * the second. The single rule here is the intended one
 * (exists:categories,id).
 */
class StoreAuctionRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            // Low fixes (L7): paymentLink is OPTIONAL now. It was
            // 'required' here even though nothing in the payment
            // flow reads it (manual payment uses
            // payment_reference on the Order) - and the column
            // itself was already nullable in the original
            // migration, so no migration is needed for this: the
            // request rule was the only thing forcing it. The
            // column itself stays for now; removing it is a later
            // step (it is still exposed by AuctionResource).
            'paymentLink' => 'nullable|string',
            'images' => 'required|array|min:1',
            'images.*' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
            // Medium fixes (M16): a negative starting price would
            // trip the DB CHECK - fail with 422 here instead.
            'starting_price' => 'required|numeric|min:0',
            // Dashboard QA (H12): current_price is server-managed
            // only (set by BidService when a bid is placed, or by
            // BidController::destroy on delete). A create with
            // current_price=999 used to store 999.00 before any bid
            // existed - a phantom price that broke the
            // `amount > current_price` bidding rule. Prohibited now
            // (422 when sent); new auctions always start with
            // current_price NULL.
            'current_price' => 'prohibited',
            'category_id' => 'required|integer|exists:categories,id',
            'start_time' => 'required|date|after_or_equal:now',
            'end_time' => 'required|date|after:start_time',
            // Wave 1 (H2): anti-sniping settings, both optional.
            'anti_sniping_enabled' => 'nullable|boolean',
            'extend_minutes' => 'nullable|integer|min:1|max:30',
            // Wave 2-A (E6): reserve price, optional (null = no reserve).
            'reserve_price' => 'nullable|numeric|min:0',
            // Wave Final (A5): lifecycle status. Optional - when
            // omitted the database default ('active') applies, so
            // admin-created auctions keep behaving exactly as today.
            // Sellers never reach this request with a status they
            // control: SellerAuctionController forces 'draft'.
            'status' => 'nullable|in:draft,scheduled,active',
        ];
    }
}
