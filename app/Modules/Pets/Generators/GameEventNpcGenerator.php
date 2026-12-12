<?php

namespace App\Modules\Pets\Generators;

use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\DTO\GameEventProtocol;
use App\Modules\Pets\Enums\ExhibitionClass;
use App\Modules\Pets\Enums\PetStat;

final class GameEventNpcGenerator
{
    public function __construct(private GameEventRandomness $randomness) {}

    /**
     * @param  array<string, mixed>  $reference
     * @return array<string, mixed>
     */
    public function generate(array $reference, string $division, string $key, int $index, ?string $name = null, int $offspringCount = 3): array
    {
        $name ??= 'NPC #'.($index + 1);
        $draws = $this->randomness->draws($key, 12);
        $tier = str_starts_with($division, 'champion') ? 2 : (str_starts_with($division, 'open') ? 1 : 0);
        $exhibitionClass = ExhibitionClass::tryFrom($reference['exhibition_class'] ?? '');
        if ($exhibitionClass !== null) {
            $tier = $exhibitionClass->competesForBreedTitles() ? 1 : 0;
        }
        $stats = [];
        foreach (PetStat::cases() as $offset => $stat) {
            $stats[$stat->value] = (int) round(25 + $tier * 35 + $draws[$offset] * 30);
        }
        $maximumExterior = isset($reference['profile'], $reference['regulation']) && ($reference['regulation']['format'] ?? null) === 'conformation' ? 100 : 85;
        $exterior = ['type' => 60 + $draws[6] * ($maximumExterior - 60), 'structure' => 60 + $draws[7] * ($maximumExterior - 60), 'movement' => 60 + $draws[8] * ($maximumExterior - 60)];

        return [
            'version' => GameEventProtocol::SNAPSHOT_VERSION,
            'age_months' => $reference['age_months'] ?? null, 'sex' => $reference['sex'] ?? null,
            'exhibition_class' => $reference['exhibition_class'] ?? null,
            ...(isset($reference['nosework_time_limit']) ? ['nosework_time_limit' => $reference['nosework_time_limit']] : []),
            ...(isset($reference['show_presentation_multipliers']) ? ['show_presentation_multipliers' => $reference['show_presentation_multipliers']] : []),
            ...(isset($reference['profile']) ? [
                'profile' => [...$reference['profile'], 'id' => null, 'name' => $name, 'championships' => match ($exhibitionClass) {
                    ExhibitionClass::Champion => ['CH_RUS'], ExhibitionClass::ClubChampion => ['CH_CLUB'], default => [],
                }],
                'regulation' => $reference['regulation'] ?? [],
            ] : []),
            'name' => $name, 'breed' => $reference['breed'], 'breed_id' => $reference['breed_id'], 'size' => $reference['size'],
            'stats' => $stats, 'potentials' => array_fill_keys(array_keys($stats), 140),
            'states' => ['health' => 100, 'energy' => 90, 'satiety' => 90, 'hydration' => 90, 'mood' => 85, 'cleanliness' => 90, 'bond' => 70],
            'skills' => ['keen_nose' => $tier + 1, 'search' => $tier + 1], 'exterior' => $exterior,
            'career_experience' => $tier * 40, 'gear' => [], 'modifiers' => [],
            'offspring' => $this->offspring($tier, $key, $offspringCount),
        ];
    }

    /**
     * @return list<array{exterior:array<string, float>, titles:list<array{code:string}>}>
     */
    private function offspring(int $tier, string $key, int $count): array
    {
        if ($count === 0) {
            return [];
        }
        $familyDraws = $this->randomness->draws($key.':offspring:family', 3);
        $offspring = [];
        for ($index = 0; $index < $count; $index++) {
            $draws = $this->randomness->draws($key.':offspring:'.$index, 4);
            $exterior = [];
            foreach (['type', 'structure', 'movement'] as $offset => $trait) {
                $familyQuality = 60 + $tier * 8 + $familyDraws[$offset] * 15;
                $exterior[$trait] = max(0.0, min(100.0, $familyQuality + $draws[$offset] * 10 - 5));
            }
            $titleCount = $tier === 0 ? 0 : $tier - 1 + (int) ($draws[3] < 0.5);
            $titles = array_slice([
                ['code' => 'conformation_daily_winner'],
                ['code' => 'conformation_weekly_winner'],
            ], 0, $titleCount);
            $offspring[] = ['exterior' => $exterior, 'titles' => $titles];
        }

        return $offspring;
    }
}
