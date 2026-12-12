<?php

namespace App\Modules\Pets\DTO;

use App\Models\PetDisease;
use Carbon\CarbonImmutable;

final readonly class PreparedVeterinaryVisit
{
    public function __construct(
        public VeterinaryServiceDefinition $definition,
        public CarbonImmutable $performedAt,
        public ?PetDisease $episode = null,
        public ?CarbonImmutable $availableAt = null,
    ) {}
}
