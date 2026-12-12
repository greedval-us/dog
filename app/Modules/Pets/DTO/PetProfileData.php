<?php

namespace App\Modules\Pets\DTO;

use App\Models\CharacterTrait;
use App\Models\Dog;
use App\Models\Pet;
use App\Modules\Pets\Calculators\ExteriorGeneticsCalculator;
use App\Modules\Pets\Enums\DogSize;
use App\Modules\Pets\Enums\PetSex;
use Illuminate\Contracts\Support\Arrayable;

/**
 * @implements Arrayable<string, mixed>
 *
 * @phpstan-import-type Age from PetAgeData
 */
final readonly class PetProfileData implements Arrayable
{
    /**
     * @param  list<string>  $traits
     * @param  array<string, float>  $states
     * @param  array{value: float, maximum: int}  $energy
     * @param  array<string, array{value: int, potential: int}>  $stats
     * @param  array{status: string, archivedAt: string|null, canRetire: bool, retirementEligibleAt: string, automaticRetirementAt: string|null}  $lifecycle
     * @param  array{type: int, structure: int, movement: int}  $exterior
     * @param  list<array{name: string, discipline: string, frequency: string, awardedAt: string}>  $titles
     * @param  array{months: int, years: int, remainingMonths: int, stage: string}|array{}  $age
     */
    public function __construct(
        public int $id,
        public string $name,
        public PetSex $sex,
        public DogSize $size,
        public int $generation,
        public ?string $description,
        public string $bornAt,
        public bool $isPurebred,
        public bool $isFavorite,
        public array $traits,
        public string $breed,
        public string $coatColor,
        public array $states,
        public array $energy,
        public array $stats,
        public array $lifecycle,
        public bool $hasPedigree = false,
        public array $exterior = ExteriorGeneticsCalculator::DEFAULT_EXTERIOR,
        public array $titles = [],
        public array $age = [],
    ) {}

    public static function fromModel(Pet $pet, Dog $dog, string $locale): self
    {
        return new self(
            id: $pet->id,
            name: $pet->name,
            sex: $pet->sex,
            size: $pet->size,
            generation: $pet->generation,
            description: $pet->description,
            bornAt: $pet->born_at->toIso8601String(),
            isPurebred: $pet->is_purebred,
            isFavorite: $pet->is_favorite,
            traits: array_values($pet->characterTraits->map(fn (CharacterTrait $trait): string => $trait->code)->all()),
            breed: $dog->localizedName($locale),
            coatColor: $dog->localizedCoatColor($pet->coat_color, $locale),
            states: $pet->statePercentages(),
            energy: ['value' => $pet->energy, 'maximum' => $pet->energy_max],
            stats: PetStatSnapshot::fromPet($pet)->withPotentials(),
            lifecycle: [
                'status' => $pet->lifecycleStatus(),
                'archivedAt' => $pet->archivedAt()?->toIso8601String(),
                'canRetire' => $pet->canRetire(now()),
                'retirementEligibleAt' => $pet->retirementEligibleAt()->toIso8601String(),
                'automaticRetirementAt' => $pet->automaticRetirementAt()?->toIso8601String(),
            ],
            hasPedigree: $pet->hasPedigree(),
            exterior: $pet->exterior,
            titles: PetTitleData::fromPet($pet, $locale),
            age: PetAgeData::fromPet($pet),
        );
    }

    /** @return array{id: int, name: string, sex: string, size: string, generation: int, description: string|null, bornAt: string, age: Age|array{}, isPurebred: bool, isFavorite: bool, traits: list<string>, breed: string, coatColor: string, states: array<string, float>, energy: array{value: float, maximum: int}, stats: array<string, array{value: int, potential: int}>, lifecycle: array{status: string, archivedAt: string|null, canRetire: bool, retirementEligibleAt: string, automaticRetirementAt: string|null}, hasPedigree: bool, exterior: array{type: int, structure: int, movement: int}, titles: list<array{name: string, discipline: string, frequency: string, awardedAt: string}>} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sex' => $this->sex->value,
            'size' => $this->size->value,
            'generation' => $this->generation,
            'description' => $this->description,
            'bornAt' => $this->bornAt,
            'age' => $this->age,
            'isPurebred' => $this->isPurebred,
            'isFavorite' => $this->isFavorite,
            'traits' => $this->traits,
            'breed' => $this->breed,
            'coatColor' => $this->coatColor,
            'states' => $this->states,
            'energy' => $this->energy,
            'stats' => $this->stats,
            'lifecycle' => $this->lifecycle,
            'hasPedigree' => $this->hasPedigree,
            'exterior' => $this->exterior,
            'titles' => $this->titles,
        ];
    }
}
