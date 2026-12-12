<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\PetLifecycleSnapshot;

/** @phpstan-import-type BoardingPeriod from PetBoardingRules */
final readonly class PetLifecycleCalculator
{
    public function __construct(private PetDecayCalculator $decay) {}

    /**
     * @return array{values:array<string,float|int>,remainders:array<string,float>,stateUpdatedAt:int,statsUpdatedAt:int,boarding:list<BoardingPeriod>,diedAt:?int}
     */
    public function advance(int $requestedAt, PetLifecycleSnapshot $snapshot): array
    {
        $stateAt = $snapshot->stateUpdatedAt;
        $statsAt = $snapshot->statsUpdatedAt;
        $naturalDeathAt = max($snapshot->naturalDeathAt, $stateAt, $statsAt);
        $until = min($requestedAt, $naturalDeathAt);
        $diedAt = $snapshot->states['health'] <= 0 ? min($stateAt, $until) : null;
        $boarding = $snapshot->boarding;
        $values = [];
        if ($until > $stateAt) {
            $result = $this->decay->statesUntilDeath($snapshot->states, $snapshot->maximums, $stateAt, $until, $snapshot->effects, $boarding, $snapshot->age);
            $values = $result['values'];
            $diedAt = $result['diedAt'];
            $stateAt = $diedAt ?? $until;
        }

        $until = $diedAt ?? $until;
        $remainders = $snapshot->remainders;
        if ($until > $statsAt) {
            $decayed = $this->decay->stats($snapshot->stats, $remainders, $statsAt, $until, $snapshot->effects, $boarding, $snapshot->age);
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
