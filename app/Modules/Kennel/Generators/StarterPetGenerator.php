<?php

namespace App\Modules\Kennel\Generators;

use App\Modules\Pets\DTO\NewPetData;
use App\Modules\Pets\Enums\PetSex;
use InvalidArgumentException;
use Random\Randomizer;

final class StarterPetGenerator
{
    public const int POTENTIAL_VARIATION_PERCENT = 10;

    private const int MINIMUM_EXTERIOR = 65;

    private const int MAXIMUM_EXTERIOR = 90;

    public function __construct(private Randomizer $randomizer) {}

    /**
     * @param  list<string>  $coatColors
     * @param  array<string, int>  $breedPotentials
     * @param  list<string>  $excludedCoatColors
     */
    public function generate(string $name, array $coatColors, array $breedPotentials = [], array $excludedCoatColors = []): NewPetData
    {
        $coatColors = array_values(array_diff($coatColors, $excludedCoatColors));
        if ($coatColors === []) {
            throw new InvalidArgumentException('At least one coat color is required.');
        }

        $sexes = PetSex::cases();

        $sex = $sexes[$this->randomizer->getInt(0, count($sexes) - 1)];
        $coatColor = $coatColors[$this->randomizer->getInt(0, count($coatColors) - 1)];
        $potentials = [];

        foreach ($breedPotentials as $column => $maximum) {
            $minimum = max(1, (int) ceil($maximum * ((100 - self::POTENTIAL_VARIATION_PERCENT) / 100)));
            $maximum = min(2147483647, (int) floor($maximum * ((100 + self::POTENTIAL_VARIATION_PERCENT) / 100)));
            $potentials[$column] = $this->randomizer->getInt($minimum, $maximum);
        }

        return new NewPetData(
            name: $name,
            sex: $sex,
            coatColor: $coatColor,
            potentials: $potentials,
            exterior: [
                'type' => $this->randomizer->getInt(self::MINIMUM_EXTERIOR, self::MAXIMUM_EXTERIOR),
                'structure' => $this->randomizer->getInt(self::MINIMUM_EXTERIOR, self::MAXIMUM_EXTERIOR),
                'movement' => $this->randomizer->getInt(self::MINIMUM_EXTERIOR, self::MAXIMUM_EXTERIOR),
            ],
        );
    }
}
