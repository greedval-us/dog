<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Modules\Pets\Calculators\ListingPriceRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PublishBreedingListingRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'pet_id' => ['required', 'integer', 'min:1'],
            'price' => ['required', 'integer', 'min:'.ListingPriceRules::MINIMUM, 'max:'.ListingPriceRules::MAXIMUM],
        ];
    }
}
