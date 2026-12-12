<?php

namespace App\Modules\Pets\Queries;

use App\Models\Training;
use App\Modules\Pets\Calculators\TrainingRules;
use App\Modules\Pets\DTO\CareOption;

final class GetExecutableTraining
{
    public function __construct(private TrainingOptionMapper $mapper) {}

    public function handle(string $variant): ?CareOption
    {
        $id = TrainingRules::trainingId($variant);
        if ($id === null) {
            return null;
        }

        $training = Training::query()->where('is_active', true)->with('statusEffect')->find($id);

        return $training === null ? null : $this->mapper->map($training, 'en');
    }
}
