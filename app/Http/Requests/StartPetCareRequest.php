<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Modules\Pets\Calculators\PetCareRules;
use App\Modules\Pets\Calculators\TrainingRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartPetCareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /** @return array<string, array<mixed>> */
    public function rules(PetCareRules $rules): array
    {
        $variant = $this->input('variant');

        return [
            'variant' => ['required', 'string', 'max:32', Rule::when(
                ! is_string($variant) || TrainingRules::trainingId($variant) === null,
                [Rule::in($rules->variants())],
            )],
            'token' => ['required', 'uuid'],
            'items' => ['present', Rule::array($rules->itemCategories())],
            'items.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    /** @return array<string, int> */
    public function itemIds(): array
    {
        return array_map(fn ($id): int => (int) $id, $this->validated('items'));
    }
}
