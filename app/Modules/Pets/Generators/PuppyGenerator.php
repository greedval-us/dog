<?php

namespace App\Modules\Pets\Generators;

use App\Modules\Pets\Calculators\BreedingGeneticsCalculator;
use App\Modules\Pets\Calculators\BreedingRules;
use App\Modules\Pets\Calculators\ExteriorGeneticsCalculator;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Pets\Enums\PetStat;
use InvalidArgumentException;
use Random\Randomizer;

/** @phpstan-type Offspring array{sex: string, coat_color: string, potentials: array<string, int>, exterior: array{type: int, structure: int, movement: int}} */
final class PuppyGenerator
{
    private const int POTENTIAL_SCALE = 10_000;

    public function __construct(private Randomizer $randomizer, private BreedingGeneticsCalculator $genetics, private ExteriorGeneticsCalculator $exterior = new ExteriorGeneticsCalculator) {}

    /**
     * @param  array<string, array{value: int, potential: int}>  $fatherStats
     * @param  array<string, array{value: int, potential: int}>  $motherStats
     * @param  array<string, int>  $colorWeights
     * @param  array{type: int, structure: int, movement: int}  $fatherExterior
     * @param  array{type: int, structure: int, movement: int}  $motherExterior
     * @return list<Offspring>
     */
    public function generate(
        array $fatherStats,
        array $motherStats,
        array $colorWeights,
        array $fatherExterior = ExteriorGeneticsCalculator::DEFAULT_EXTERIOR,
        array $motherExterior = ExteriorGeneticsCalculator::DEFAULT_EXTERIOR,
    ): array {
        if ($colorWeights === [] || array_filter($colorWeights, static fn (int $weight): bool => $weight < 1) !== []) {
            throw new InvalidArgumentException('A positive offspring coat distribution is required.');
        }

        $ranges = [];

        foreach (PetStat::cases() as $stat) {
            if (! isset($fatherStats[$stat->value], $motherStats[$stat->value])) {
                throw new InvalidArgumentException('Both parents require all six characteristic snapshots.');
            }

            $father = $fatherStats[$stat->value];
            $mother = $motherStats[$stat->value];
            $ranges[$stat->value] = [
                $this->genetics->range($father['value'], $father['potential']),
                $this->genetics->range($mother['value'], $mother['potential']),
            ];
        }

        $puppies = [];
        $sexes = PetSex::cases();
        $count = $this->randomizer->getInt(BreedingRules::MIN_LITTER_SIZE, BreedingRules::MAX_LITTER_SIZE);

        for ($index = 0; $index < $count; $index++) {
            $potentials = [];

            foreach (PetStat::cases() as $stat) {
                [$fatherRange, $motherRange] = $ranges[$stat->value];
                $father = $this->drawPotential($fatherRange);
                $mother = $this->drawPotential($motherRange);
                $spread = $this->randomizer->getInt(BreedingGeneticsCalculator::MIN_OFFSPRING_SPREAD, BreedingGeneticsCalculator::MAX_OFFSPRING_SPREAD);
                $potentials[$stat->value] = $this->genetics->offspringPotential($father, $mother, $spread);
            }

            $puppies[] = [
                'sex' => $sexes[$this->randomizer->getInt(0, count($sexes) - 1)]->value,
                'coat_color' => $this->drawCoat($colorWeights),
                'potentials' => $potentials,
                'exterior' => $this->exterior->inherit($fatherExterior, $motherExterior, [
                    'type' => $this->drawExteriorVariation(),
                    'structure' => $this->drawExteriorVariation(),
                    'movement' => $this->drawExteriorVariation(),
                ]),
            ];
        }

        return $puppies;
    }

    /** @param array{min: float, max: float} $range */
    private function drawPotential(array $range): float
    {
        if ($range['min'] === $range['max']) {
            return $range['min'];
        }

        return $this->randomizer->getInt((int) ceil($range['min'] * self::POTENTIAL_SCALE), (int) floor($range['max'] * self::POTENTIAL_SCALE)) / self::POTENTIAL_SCALE;
    }

    private function drawExteriorVariation(): int
    {
        return $this->randomizer->getInt(-BreedingRules::EXTERIOR_VARIATION, BreedingRules::EXTERIOR_VARIATION);
    }

    /** @param array<string, int> $colorWeights */
    private function drawCoat(array $colorWeights): string
    {
        $draw = $this->randomizer->getInt(1, array_sum($colorWeights));

        foreach ($colorWeights as $color => $weight) {
            $draw -= $weight;

            if ($draw <= 0) {
                return $color;
            }
        }

        throw new InvalidArgumentException('Invalid offspring coat distribution.');
    }
}
