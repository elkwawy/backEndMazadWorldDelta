<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave 2-A (E2): the winner confirms they paid (manual payment).
 * The payment_reference is whatever the client used to pay
 * (transfer reference, receipt number, ...). It is stored on the
 * order; the admin then verifies it out-of-band and marks the
 * order paid. The status check (only pending_payment orders can
 * be confirmed) lives in the controller, which answers 409.
 */
class ConfirmPaymentRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'payment_reference' => 'required|string|max:255',
        ];
    }
}
