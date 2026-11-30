<?php

namespace App\Http\Requests;

use App\Models\Auction;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Phase 3: validation for updating an auction.
 * All fields are 'sometimes': the old update had no validation at
 * all and assigned every field unconditionally, so an update that
 * omitted a field nulled it in the database. Only provided fields
 * are updated now.
 *
 * Medium fixes (M12): 'end_time > start_time' IS enforced on
 * partial updates now - the old code skipped it because "when
 * only end_time is sent there is no start_time in the input to
 * compare against". The closure rules below compare the sent
 * value against the STORED auction (the other end of the window
 * when it is not in the input). The CHECK constraint from
 * migration 000028 is the backstop for anything that bypasses
 * this request (e.g. a direct DB write).
 */
class UpdateAuctionRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'paymentLink' => 'sometimes|nullable|string',
            'images' => 'sometimes|array|min:1',
            'images.*' => 'image|mimes:jpeg,png,jpg,gif|max:2048',
            // Dashboard QA (B22): the stored image paths (or the
            // public URLs the API returned for them) to KEEP when
            // updating. Combined with new `images[]` files; see
            // AuctionController::update for the behaviour matrix.
            // Unknown values are ignored (never an error).
            'existing_images' => 'sometimes|array',
            'existing_images.*' => 'string',
            // Medium fixes (M16): a negative starting price would
            // trip the DB CHECK - fail with 422 here instead.
            'starting_price' => 'sometimes|numeric|min:0',
            // High fixes (H3): current_price is NOT an editable
            // field - it changes only through BidService when a
            // bid is placed (or when an admin deletes a bid, see
            // BidController::destroy). Accepting it here let an
            // admin or a seller move the price under live bids.
            'category_id' => 'sometimes|integer|exists:categories,id',
            'start_time' => ['sometimes', 'date', function ($attribute, $value, $fail) {
                $this->validateWindow($value, $this->input('end_time'), 'start_time', $fail);
            }],
            'end_time' => ['sometimes', 'date', function ($attribute, $value, $fail) {
                $this->validateWindow($this->input('start_time'), $value, 'end_time', $fail);
            }],
            // Wave 1 (H2): anti-sniping settings, both optional.
            'anti_sniping_enabled' => 'sometimes|boolean',
            'extend_minutes' => 'sometimes|integer|min:1|max:30',
            // Wave 2-A (E6): reserve price, optional (null = no reserve).
            'reserve_price' => 'sometimes|nullable|numeric|min:0',
            // Wave Final (A5): admins may move an auction between
            // draft / scheduled / active (see the publish endpoint
            // for the guarded transition). A seller updating their
            // own auction has 'status' stripped in the controller -
            // sellers can never publish their own auctions.
            'status' => 'sometimes|in:draft,scheduled,active',
        ];
    }

    /**
     * Medium fixes (M12): end_time must be after start_time,
     * where each end of the window comes from the request when
     * sent, otherwise from the stored auction. Either end may be
     * NULL (no start / no deadline) - a NULL end never violates
     * the rule. The auction is loaded once per request and cached
     * on the request object.
     */
    private function validateWindow(mixed $start, mixed $end, string $field, \Closure $fail): void
    {
        $auction = $this->route('id') !== null
            ? Auction::find($this->route('id'))
            : null;

        $startTime = $start ?? $auction?->start_time;
        $endTime = $end ?? $auction?->end_time;

        if ($startTime === null || $endTime === null) {
            return;
        }

        $startTime = $startTime instanceof \DateTimeInterface
            ? \Carbon\Carbon::parse($startTime)
            : \Carbon\Carbon::parse((string) $startTime);
        $endTime = $endTime instanceof \DateTimeInterface
            ? \Carbon\Carbon::parse($endTime)
            : \Carbon\Carbon::parse((string) $endTime);

        if ($endTime->lte($startTime)) {
            $fail('The end time must be after the start time.');
        }
    }
}
