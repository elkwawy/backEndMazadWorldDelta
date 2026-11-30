<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave Final (A6): an admin reviews a fraud flag.
 *
 * The status transition itself (to 'reviewed') happens in the
 * controller; this request only validates the optional admin
 * note that is stored with the review. The note is the audit
 * trail: what the admin found and why the flag was closed.
 */
class ReviewFraudFlagRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'admin_note' => 'nullable|string|max:1000',
        ];
    }
}
