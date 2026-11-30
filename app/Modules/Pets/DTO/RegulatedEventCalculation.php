<?php

namespace App\Modules\Pets\DTO;

final readonly class RegulatedEventCalculation
{
    /**
     * @param  array<int,array<string,mixed>>  $results
     * @param  array<int,int|null>  $ranks
     * @param  list<array<string,mixed>>  $awards
     */
    public function __construct(
        public array $results,
        public array $ranks,
        public array $awards,
    ) {}
}
