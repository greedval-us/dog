<?php

namespace App\Modules\Pets\DTO;

use App\Models\CharacterTrait;
use App\Models\Pet;

/**
 * @phpstan-import-type Age from PetAgeData
 *
 * @phpstan-type Summary array{id: int, name: string, breed: string, sex: string, coatColor: string, generation: int, age: Age, status: string, hasPedigree: bool, exterior: array{type: int, structure: int, movement: int}, titles: list<array{name: string, discipline: string, frequency: string, awardedAt: string}>}
 * @phpstan-type Profile array{id: int, name: string, breed: string, sex: string, size: string, coatColor: string, generation: int, description: string|null, bornAt: string, age: Age, isPurebred: bool, traits: list<string>, stats: array<string, array{value: int, potential: int}>, lifecycle: array{status: string, archivedAt: string|null}, hasPedigree: bool, exterior: array{type: int, structure: int, movement: int}, titles: list<array{name: string, discipline: string, frequency: string, awardedAt: string}>}
 */
final readonly class PublicPetProfileData
{
    /** @return Profile */
    public static function fromModel(Pet $pet, string $locale): array
    {
        return [
            'id' => $pet->id,
            'name' => $pet->name,
            'breed' => $pet->dog->localizedName($locale),
            'sex' => $pet->sex->value,
            'size' => $pet->size->value,
            'coatColor' => $pet->dog->localizedCoatColor($pet->coat_color, $locale),
            'generation' => $pet->generation,
            'description' => $pet->description,
            'bornAt' => $pet->born_at->toIso8601String(),
            'age' => PetAgeData::fromPet($pet),
            'isPurebred' => $pet->is_purebred,
            'traits' => array_values($pet->characterTraits->map(fn (CharacterTrait $trait): string => $trait->code)->all()),
            'stats' => PetStatSnapshot::fromPet($pet)->withPotentials(),
            'lifecycle' => [
                'status' => $pet->lifecycleStatus(),
                'archivedAt' => $pet->archivedAt()?->toIso8601String(),
            ],
            'hasPedigree' => $pet->hasPedigree(),
            'exterior' => $pet->exterior,
            'titles' => PetTitleData::fromPet($pet, $locale),
        ];
    }

    /** @return Summary */
    public static function summary(Pet $pet, string $locale): array
    {
        return [
            'id' => $pet->id,
            'name' => $pet->name,
            'breed' => $pet->dog->localizedName($locale),
            'sex' => $pet->sex->value,
            'coatColor' => $pet->dog->localizedCoatColor($pet->coat_color, $locale),
            'age' => PetAgeData::fromPet($pet),
            'generation' => $pet->generation,
            'status' => $pet->lifecycleStatus(),
            'hasPedigree' => $pet->hasPedigree(),
            'exterior' => $pet->exterior,
            'titles' => PetTitleData::fromPet($pet, $locale),
        ];
    }
}
