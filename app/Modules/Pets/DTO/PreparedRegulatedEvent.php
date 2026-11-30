<?php

namespace App\Modules\Pets\DTO;

final readonly class PreparedRegulatedEvent
{
    public function __construct(
        public string $fingerprint,
        public RegulatedEventCalculation $calculation,
    ) {}
}
