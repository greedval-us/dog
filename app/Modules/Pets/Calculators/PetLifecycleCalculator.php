<?php

namespace App\Modules\Pets\Calculators;

/**
 * @phpstan-import-type BoardingPeriod from PetBoardingRules
 * @phpstan-import-type Effect from PetStatusRules
 * @phpstan-import-type Aging from PetDecayCalculator
 */
final readonly class PetLifecycleCalculator
{
    public function __construct(private PetDecayCalculator $decay) {}

    /**
     * @param  array{values:array<string,float>,maximums:array<string,int>,updatedAt:int}  $states
     * @param  array{values:array<string,int>,remainders:array<string,float>,updatedAt:int}  $stats
     * @param  list<Effect>  $effects
     * @param  list<BoardingPeriod>  $boarding
     * @param  Aging  $age
     * @return array{values:array<string,float|int>,remainders:array<string,float>,stateUpdatedAt:int,statsUpdatedAt:int,boarding:list<BoardingPeriod>,diedAt:?int}
     */
    public function advance(int $requestedAt, int $naturalDeathAt, array $states, array $stats, array $effects, array $boarding, array $age): array
    {
        $stateAt = $states['updatedAt'];
        $statsAt = $stats['updatedAt'];
        $naturalDeathAt = max($naturalDeathAt, $stateAt, $statsAt);
        $until = min($requestedAt, $naturalDeathAt);
        $diedAt = $states['values']['health'] <= 0 ? min($stateAt, $until) : null;
        $values = [];
        if ($until > $stateAt) {
            $result = $this->decay->statesUntilDeath($states['values'], $states['maximums'], $stateAt, $until, $effects, $boarding, $age);
            $values = $result['values'];
            $diedAt = $result['diedAt'];
            $stateAt = $diedAt ?? $until;
        }

        $until = $diedAt ?? $until;
        $remainders = $stats['remainders'];
        if ($until > $statsAt) {
            $decayed = $this->decay->stats($stats['values'], $remainders, $statsAt, $until, $effects, $boarding, $age);
            $values += $decayed['values'];
            $remainders = $decayed['remainders'];
            $statsAt = $until;
        }

        $consumedThrough = min($stateAt, $statsAt);

        return [
            'values' => $values,
            'remainders' => $remainders,
            'stateUpdatedAt' => $stateAt,
            'statsUpdatedAt' => $statsAt,
            'boarding' => array_values(array_filter($boarding, static fn (array $period): bool => $period['ends_at'] > $consumedThrough)),
            'diedAt' => $diedAt ?? ($requestedAt >= $naturalDeathAt ? $naturalDeathAt : null),
        ];
    }
}
