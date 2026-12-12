<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Inventory\Calculators\ItemQuality;
use App\Modules\Pets\Enums\PetStat;

final class TrainingRules
{
    public const string EQUIPMENT_CATEGORY = 'sports';

    public static function variant(int $id): string
    {
        return 'training:'.$id;
    }

    public static function trainingId(string $variant): ?int
    {
        if (preg_match('/\Atraining:([1-9][0-9]*)\z/', $variant, $matches) !== 1) {
            return null;
        }

        $id = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /** @param array<string, mixed> $gains
     * @param  array<string, mixed>  $costs
     */
    public function valid(array $gains, array $costs, int $energy, int $duration, int $cooldown): bool
    {
        if (count($gains) < 1 || count($gains) > 2 || $energy < 1 || $costs === []
            || $duration < GameplayTiming::MIN_SECONDS || $duration > GameplayTiming::MAX_SECONDS
            || $cooldown < GameplayTiming::MIN_SECONDS || $cooldown > GameplayTiming::MAX_SECONDS) {
            return false;
        }
        foreach ($gains as $stat => $gain) {
            if (PetStat::tryFrom($stat) === null || ! is_int($gain) || $gain < 1 || $gain > 100) {
                return false;
            }
        }
        foreach ($costs as $state => $cost) {
            if (! in_array($state, ['health', 'satiety', 'hydration', 'mood', 'cleanliness', 'bond'], true) || ! is_int($cost) || $cost < 1 || $cost > 100) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, int> $base
     * @param  array<string, float>  $states
     * @param  array<string, int>  $remaining
     * @return array<string, int>
     */
    public function gains(array $base, int $quality, array $states, array $remaining): array
    {
        $factor = (0.5 + ItemQuality::clamp($quality) / ItemQuality::MAXIMUM)
            * (0.5 + max(0, min(100, $states['mood'])) / 200)
            * (0.5 + max(0, min(100, $states['bond'])) / 200);
        $gains = [];
        foreach ($base as $stat => $gain) {
            $gains[$stat] = min(max(0, $remaining[$stat]), max(1, (int) round($gain * $factor)));
        }

        return $gains;
    }
}
