<?php

namespace App\Http\Requests;

use App\Modules\Pets\Calculators\ListingPriceRules;
use Illuminate\Contracts\Validation\ValidationRule;

class PublishPetSaleRequest extends PetOwnerRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['price' => ['required', 'integer', 'min:'.ListingPriceRules::MINIMUM, 'max:'.ListingPriceRules::MAXIMUM]];
    }
}
