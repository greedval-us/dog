<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\PetLifecycleSnapshot;
use App\Modules\Pets\DTO\PetLifecycleTransition;

final readonly class PetLifecycleCalculator
{
    public function __construct(private PetDecayCalculator $decay) {}

    public function advance(int $requestedAt, PetLifecycleSnapshot $snapshot): PetLifecycleTransition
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

        return new PetLifecycleTransition(
            values: $values,
            remainders: $remainders,
            stateUpdatedAt: $stateAt,
            statsUpdatedAt: $statsAt,
            boarding: array_values(array_filter($boarding, static fn (array $period): bool => $period['ends_at'] > $consumedThrough)),
            diedAt: $diedAt ?? ($requestedAt >= $naturalDeathAt ? $naturalDeathAt : null),
        );
    }
}
