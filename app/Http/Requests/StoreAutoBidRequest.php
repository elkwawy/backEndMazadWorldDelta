<?php

namespace App\Http\Requests;

use App\Models\Auction;
use App\Services\AutoBidService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Wave 2-A (H1): a client sets (or updates) their auto-bid
 * maximum for one auction.
 *
 * Business rules (422 when violated):
 *   - the auction must exist and be 'active';
 *   - max_amount must cover at least one auto-bid step above the
 *     price in force (current_price, or starting_price when no
 *     bid exists yet) - an auto-bid that cannot cover even one
 *     step above the current price could never bid, so it is
 *     rejected here (medium fixes, M22). The step comes from the
 *     same tiers AutoBidService uses, so the rule and the rounds
 *     can never disagree.
 * These checks need the auction row, so they live in
 * withValidator() rather than in rules().
 */
class StoreAutoBidRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'auction_id' => 'required|integer|exists:auctions,id',
            'max_amount' => 'required|numeric|min:0',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $data = $validator->validated();

            if (! isset($data['auction_id'], $data['max_amount'])) {
                return;
            }

            $auction = Auction::find($data['auction_id']);

            if (! $auction) {
                return;
            }

            if ($auction->status !== 'active') {
                $validator->errors()->add(
                    'auction_id',
                    'Auto-bidding is only available on active auctions.'
                );

                return;
            }

            // Low fixes (L8): the price in force comes from the
            // model helper now (M21 "NULL prices are 0" is the
            // ?? 0 here).
            $floor = (float) ($auction->effectivePrice() ?? 0);

            // Medium fixes (M22): the max must cover at least one
            // full step above the floor. A max of exactly floor
            // (or floor + less than one step) could never place a
            // single auto-bid round, so it is rejected with the
            // step in the message.
            $step = app(AutoBidService::class)->stepFor($floor);

            if ((float) $data['max_amount'] < $floor + $step) {
                $validator->errors()->add(
                    'max_amount',
                    'The maximum amount must be at least '.($floor + $step).' (the current price plus one auto-bid step of '.$step.').'
                );
            }
        });
    }
}
