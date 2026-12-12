<?php

namespace App\Modules\Pets\DTO;

use App\Models\Pet;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Enums\PetState;

/**
 * @phpstan-import-type BoardingPeriod from \App\Modules\Pets\Calculators\PetBoardingRules
 * @phpstan-import-type Effect from \App\Modules\Pets\Calculators\PetStatusRules
 * @phpstan-import-type Aging from \App\Modules\Pets\Calculators\PetDecayCalculator
 */
final readonly class PetLifecycleSnapshot
{
    /**
     * @param  array<string, float>  $states
     * @param  array<string, int>  $maximums
     * @param  array<string, int>  $stats
     * @param  array<string, float>  $remainders
     * @param  list<Effect>  $effects
     * @param  list<BoardingPeriod>  $boarding
     * @param  Aging  $age
     */
    private function __construct(
        public int $naturalDeathAt,
        public int $stateUpdatedAt,
        public int $statsUpdatedAt,
        public array $states,
        public array $maximums,
        public array $stats,
        public array $remainders,
        public array $effects,
        public array $boarding,
        public array $age,
    ) {}

    public static function fromPet(Pet $pet): self
    {
        $states = [];
        $maximums = [];
        foreach (PetState::cases() as $state) {
            $states[$state->value] = (float) $pet->getAttribute($state->value);
            $maximums[$state->value] = (int) $pet->getAttribute($state->maximumColumn());
        }

        return new self(
            naturalDeathAt: $pet->naturalDeathAt()->getTimestamp(),
            stateUpdatedAt: $pet->state_updated_at->getTimestamp(),
            statsUpdatedAt: $pet->stats_updated_at->getTimestamp(),
            states: $states,
            maximums: $maximums,
            stats: PetStatSnapshot::valuesFor($pet),
            remainders: $pet->stat_decay_remainders ?? [],
            effects: [...($pet->buffs ?? []), ...($pet->debuffs ?? [])],
            boarding: $pet->boarding_periods ?? [],
            age: ['born_at' => $pet->born_at->getTimestamp(), 'lifespan_months' => $pet->lifespan_months ?? PetAgeRules::DEFAULT_LIFESPAN_MONTHS],
        );
    }
}
