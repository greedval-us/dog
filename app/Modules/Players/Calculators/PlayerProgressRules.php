<?php

namespace App\Modules\Players\Calculators;

use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Enums\AchievementMetric;

final class PlayerProgressRules
{
    private const array CARE_GROUPS = [
        'care.play' => ['care.attention', 'care.toy'],
        'care.groom' => ['care.wash', 'care.care'],
        'care.rest' => ['care.nap', 'care.sleep'],
    ];

    /**
     * @param  array<string, int>  $statistics
     * @return array{playCount:int, groomingCount:int, restCount:int}
     */
    public static function careCounts(array $statistics): array
    {
        return [
            'playCount' => self::sumGroup($statistics, 'care.play'),
            'groomingCount' => self::sumGroup($statistics, 'care.groom'),
            'restCount' => self::sumGroup($statistics, 'care.rest'),
        ];
    }

    /** @param array<string, int> $statistics */
    private static function sumGroup(array $statistics, string $group): int
    {
        $count = 0;
        foreach (self::CARE_GROUPS[$group] as $code) {
            $count += $statistics[$code] ?? 0;
        }

        return $count;
    }

    /** @param array<string, int> $statistics */
    public static function veterinaryCount(array $statistics): int
    {
        return array_sum(array_filter($statistics, static fn (string $code): bool => str_starts_with($code, 'veterinary.'), ARRAY_FILTER_USE_KEY));
    }

    public static function questEvent(string $code): ?string
    {
        foreach (self::CARE_GROUPS as $event => $codes) {
            if (in_array($code, $codes, true)) {
                return $event;
            }
        }

        return match ($code) {
            'veterinary.checkup', 'veterinary.vaccination', 'veterinary.treatment' => 'veterinary.visit',
            'competition', 'exhibition' => 'event.result',
            'care.meal', 'care.water', 'care.walk', 'training', 'skill_training', 'work' => $code,
            default => null,
        };
    }

    /** @return list<AchievementMetric> */
    public static function affectedMetrics(PlayerProgressFact $fact): array
    {
        $metrics = [AchievementMetric::FirstDog, AchievementMetric::ActiveDays];
        $codeMetrics = match ($fact->code) {
            'care.meal' => [AchievementMetric::Meals, AchievementMetric::DailyMeals],
            'care.wash' => [AchievementMetric::Washes],
            'skill_training' => [AchievementMetric::Skills],
            'work' => [AchievementMetric::Jobs],
            'competition' => [...AchievementMetric::COMPETITION, ...AchievementMetric::RECURRING_EVENTS],
            'exhibition' => [...AchievementMetric::EXHIBITION, ...AchievementMetric::RECURRING_EVENTS],
            default => str_starts_with($fact->code, 'veterinary.') ? [AchievementMetric::Veterinary] : [],
        };
        if ($fact->walk) {
            $metrics[] = AchievementMetric::Walks;
        }
        if ($fact->training) {
            $metrics[] = AchievementMetric::Trainings;
        }
        if ($fact->competitionWin && ! in_array(AchievementMetric::CompetitionWins, $codeMetrics, true)) {
            $metrics[] = AchievementMetric::CompetitionWins;
        }
        if ($fact->exhibitionWin && ! in_array(AchievementMetric::ExhibitionWins, $codeMetrics, true)) {
            $metrics[] = AchievementMetric::ExhibitionWins;
        }

        return [...$metrics, ...$codeMetrics];
    }
}
