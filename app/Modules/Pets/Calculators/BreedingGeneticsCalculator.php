<?php

namespace App\Modules\Pets\Calculators;

use InvalidArgumentException;

final class BreedingGeneticsCalculator
{
    private const int BASIS_POINTS_PER_PERCENT = 100;

    private const int FULL_SPREAD = 100 * self::BASIS_POINTS_PER_PERCENT;

    public const int MIN_OFFSPRING_SPREAD = self::FULL_SPREAD - BreedingRules::OFFSPRING_VARIATION_PERCENT * self::BASIS_POINTS_PER_PERCENT;

    public const int MAX_OFFSPRING_SPREAD = self::FULL_SPREAD + BreedingRules::OFFSPRING_VARIATION_PERCENT * self::BASIS_POINTS_PER_PERCENT;

    private const int MAX_DATABASE_INTEGER = 2147483647;

    public function offspringPotential(float $father, float $mother, int $spread): int
    {
        return max(1, min(self::MAX_DATABASE_INTEGER, (int) round(($father + $mother) / 2 * ($spread / self::FULL_SPREAD))));
    }

    /** @return array{min: float, max: float} */
    public function range(int $current, int $potential): array
    {
        if ($potential < 1 || $potential > self::MAX_DATABASE_INTEGER) {
            throw new InvalidArgumentException('Parent genetic limits must be positive database integers.');
        }

        $current = max(0, min($potential, $current));
        $trainedPercent = $current / $potential * 100;

        $neutral = BreedingRules::NEUTRAL_TRAINING_PERCENT;
        if ($trainedPercent < $neutral) {
            $adjusted = $potential * (1 - (BreedingRules::MAX_TRAINING_PENALTY_PERCENT / 100) * ($neutral - $trainedPercent) / $neutral);

            return ['min' => $adjusted, 'max' => $adjusted];
        }

        $steps = intdiv(max(0, $current * 100 - $potential * $neutral), $potential * BreedingRules::TRAINING_STEP_PERCENT);

        return [
            'min' => $potential * (1 + $steps * (BreedingRules::MIN_STEP_BONUS_PERCENT / 100)),
            'max' => $potential * (1 + $steps * (BreedingRules::MAX_STEP_BONUS_PERCENT / 100)),
        ];
    }
}
