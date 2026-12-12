<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Modules\Pets\Calculators\ListingPriceRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PurchasePetSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'expected_price' => ['required', 'integer', 'min:'.ListingPriceRules::MINIMUM, 'max:'.ListingPriceRules::MAXIMUM],
            'purchase_token' => ['required', 'uuid'],
        ];
    }
}
