<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Modules\Players\Enums\PlayerStatus;
use Illuminate\Foundation\Http\FormRequest;

class CompleteDailyWorkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User && User::query()
            ->whereKey($this->user()->id)->where('status', PlayerStatus::Active)->exists();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'work_type_id' => ['required', 'integer', 'min:1'],
            'worked_on' => ['required', 'date_format:Y-m-d'],
            'expected_coins' => ['required', 'integer', 'min:1'],
            'expected_gems' => ['required', 'integer', 'min:0'],
        ];
    }
}
