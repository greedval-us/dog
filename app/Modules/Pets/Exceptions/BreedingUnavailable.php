<?php

namespace App\Modules\Pets\Exceptions;

use App\Modules\Pets\Calculators\PetAgeRules;

final class BreedingUnavailable extends \DomainException
{
    public function translationKey(): string
    {
        return str_replace('breeding.errors.', 'breeding.', $this->getMessage());
    }

    /** @return array{level?: int, minimum?: int, maximum?: int} */
    public function translationParameters(): array
    {
        return match ($this->getMessage()) {
            'breeding.errors.level' => ['level' => config('doglive.breeding_minimum_level')],
            'breeding.errors.young' => ['minimum' => PetAgeRules::BREEDING_MINIMUM_MONTHS],
            'breeding.errors.retired' => ['maximum' => PetAgeRules::BREEDING_MAXIMUM_MONTHS],
            default => [],
        };
    }
}
