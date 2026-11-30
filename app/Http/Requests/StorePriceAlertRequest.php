<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Wave Final (I2): a client creates a smart price alert.
 *
 * At least one of category_id / keyword is required (each is
 * required_without the other): an alert with neither would match
 * every auction on the platform and spam the client. max_price is
 * always required - the alert is a price ceiling, not a plain
 * watch. The client id never comes from the request: the
 * controller takes it from the token.
 */
class StorePriceAlertRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'category_id' => 'nullable|integer|exists:categories,id|required_without:keyword',
            'keyword' => 'nullable|string|max:100|required_without:category_id',
            'max_price' => 'required|numeric|min:0',
        ];
    }
}
