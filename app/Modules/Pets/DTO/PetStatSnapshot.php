<?php

namespace App\Modules\Pets\DTO;

use App\Models\Pet;
use App\Modules\Pets\Enums\PetStat;

final readonly class PetStatSnapshot
{
    /**
     * @param  array<string, int>  $values
     * @param  array<string, int>  $potentials
     */
    public function __construct(public array $values, public array $potentials) {}

    public static function fromPet(Pet $pet): self
    {
        $potentials = [];
        foreach (PetStat::cases() as $stat) {
            $potentials[$stat->value] = (int) $pet->getAttribute($stat->potentialColumn());
        }

        return new self(self::valuesFor($pet), $potentials);
    }

    /** @return array<string, array{value: int, potential: int}> */
    public function withPotentials(): array
    {
        $stats = [];
        foreach ($this->values as $stat => $value) {
            $stats[$stat] = ['value' => $value, 'potential' => $this->potentials[$stat]];
        }

        return $stats;
    }

    /** @return array<string, int> */
    public static function valuesFor(Pet $pet): array
    {
        $values = [];
        foreach (PetStat::cases() as $stat) {
            $values[$stat->value] = (int) $pet->getAttribute($stat->value);
        }

        return $values;
    }
}
