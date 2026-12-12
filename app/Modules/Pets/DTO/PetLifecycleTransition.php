<?php

namespace App\Modules\Pets\DTO;

use App\Modules\Pets\Calculators\PetBoardingRules;

/** @phpstan-import-type BoardingPeriod from PetBoardingRules */
final readonly class PetLifecycleTransition
{
    /**
     * @param  array<string, float|int>  $values
     * @param  array<string, float>  $remainders
     * @param  list<BoardingPeriod>  $boarding
     */
    public function __construct(
        public array $values,
        public array $remainders,
        public int $stateUpdatedAt,
        public int $statsUpdatedAt,
        public array $boarding,
        public ?int $diedAt,
    ) {}
}
