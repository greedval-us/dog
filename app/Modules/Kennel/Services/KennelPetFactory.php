<?php

namespace App\Modules\Kennel\Services;

use App\Models\Dog;
use App\Models\Pet;
use App\Modules\Kennel\Exceptions\AdoptionUnavailable;
use App\Modules\Kennel\Exceptions\StarterBreedUnavailable;
use App\Modules\Kennel\Generators\StarterPetGenerator;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Enums\PetStat;

final class KennelPetFactory
{
    private const int MAX_NAME_LENGTH = 64;

    public function __construct(private StarterPetGenerator $generator) {}

    public function normalizedName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new AdoptionUnavailable('Invalid dog purchase.');
        }

        return $name;
    }

    public function availableBreed(int $dogId): Dog
    {
        $dog = Dog::query()->find($dogId);
        if ($dog === null || ! $dog->canBeAdopted()) {
            throw new StarterBreedUnavailable;
        }

        return $dog;
    }

    public function make(Dog $dog, string $name, int $ageMonths): Pet
    {
        $pet = $dog->newPet($this->generator->generate(
            name: $name,
            coatColors: array_keys($dog->coat_colors),
            breedPotentials: $dog->only(array_map(fn (PetStat $stat): string => $stat->potentialColumn(), PetStat::cases())),
            excludedCoatColors: $dog->rareCoatColors(),
        ));
        $pet->born_at = now()->subSeconds(PetAgeRules::secondsForMonths($ageMonths));

        return $pet;
    }
}
