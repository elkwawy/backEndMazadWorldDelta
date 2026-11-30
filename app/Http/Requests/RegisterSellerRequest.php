<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave Final (H5): seller registration.
 *
 * The seller is created with status 'pending' (see
 * SellerAuthController) - registration alone grants nothing:
 * an admin must approve the account before the seller can
 * create auctions, and each auction then needs admin approval
 * to go live. Password minimum is 8 (stricter than the client
 * registration minimum of 6 - a seller account controls
 * listings and orders).
 */
class RegisterSellerRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    /**
     * Medium fixes (M6): normalise the email BEFORE validation,
     * so the unique check and the stored value both see the
     * canonical form (same rule as client registration).
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
    }

    public function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:sellers',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:50',
            'business_name' => 'nullable|string|max:255',
        ];
    }
}
