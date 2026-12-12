<?php

namespace App\Modules\Pets\Calculators;

final class BreedingRules
{
    public const int MIN_LITTER_SIZE = 2;

    public const int MAX_LITTER_SIZE = 5;

    public const int NEUTRAL_TRAINING_PERCENT = 50;

    public const int TRAINING_STEP_PERCENT = 20;

    public const int MIN_STEP_BONUS_PERCENT = 3;

    public const int MAX_STEP_BONUS_PERCENT = 5;

    public const int MAX_TRAINING_PENALTY_PERCENT = 15;

    public const int OFFSPRING_VARIATION_PERCENT = 2;

    public const int EXTERIOR_VARIATION = 5;

    /** @return list<int> */
    public static function trainingThresholds(): array
    {
        $thresholds = [];
        for ($percent = self::NEUTRAL_TRAINING_PERCENT + self::TRAINING_STEP_PERCENT; $percent <= 100; $percent += self::TRAINING_STEP_PERCENT) {
            $thresholds[] = $percent;
        }

        return $thresholds;
    }
}
