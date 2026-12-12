<?php

namespace App\Modules\Pets\Queries;

use App\Models\CoatInheritanceRule;
use App\Models\Pet;

final class GetInheritedCoatWeights
{
    private const int TOTAL_WEIGHT = 100_000;

    /** @return array<string, int> */
    public function handle(Pet $father, Pet $mother, ?BreedingPedigree $pedigree = null): array
    {
        if ($father->dog_id !== $mother->dog_id) {
            return [];
        }

        $catalog = $father->dog->coat_colors;

        if (! array_key_exists($father->coat_color, $catalog) || ! array_key_exists($mother->coat_color, $catalog)) {
            return [];
        }

        $parentColors = [$father->coat_color, $mother->coat_color];
        sort($parentColors, SORT_STRING);
        $rules = CoatInheritanceRule::query()->where('dog_id', $father->dog_id)
            ->where('first_color', $parentColors[0])->where('second_color', $parentColors[1])
            ->orderBy('offspring_color')->get();
        $baseWeights = [];

        foreach ($rules as $rule) {
            if ($rule->weight < 1 || ! array_key_exists($rule->offspring_color, $catalog)) {
                return [];
            }

            $baseWeights[$rule->offspring_color] = $rule->weight;
        }

        if ($baseWeights === []) {
            return [];
        }

        $tones = config('doglive.breeding_coat_tones')[$father->dog->breed] ?? [];
        [$colorCounts, $toneCounts, $total] = $this->ancestry($father, $mother, $tones, $pedigree ?? new BreedingPedigree);
        $weighted = [];

        foreach ($baseWeights as $color => $weight) {
            $colorFraction = $total > 0 ? ($colorCounts[$color] ?? 0) / $total : 0;
            $toneFraction = $total > 0 && isset($tones[$color]) ? ($toneCounts[$tones[$color]] ?? 0) / $total : 0;
            $weighted[$color] = $weight * (1 + 2 * $colorFraction + 2 * $toneFraction);
        }

        return $this->normalize($weighted);
    }

    /**
     * @param  array<string, string>  $tones
     * @return array{array<string, float>, array<string, float>, float}
     */
    private function ancestry(Pet $father, Pet $mother, array $tones, BreedingPedigree $pedigree): array
    {
        $colors = [];
        $toneCounts = [];
        $total = 0.0;
        $nodes = [
            ['pet' => $father, 'path' => [$father->id]],
            ['pet' => $mother, 'path' => [$mother->id]],
        ];

        for ($depth = 1; $depth <= BreedingPedigree::COAT_GENERATIONS; $depth++) {
            $weight = 1 / (2 ** ($depth - 1));
            $next = [];

            foreach ($nodes as $node) {
                $pet = $node['pet'];
                $colors[$pet->coat_color] = ($colors[$pet->coat_color] ?? 0.0) + $weight;
                $total += $weight;

                if (isset($tones[$pet->coat_color])) {
                    $tone = $tones[$pet->coat_color];
                    $toneCounts[$tone] = ($toneCounts[$tone] ?? 0.0) + $weight;
                }

                if ($depth < BreedingPedigree::COAT_GENERATIONS) {
                    foreach (array_filter([$pet->father_id, $pet->mother_id]) as $id) {
                        if (! in_array($id, $node['path'], true)) {
                            $next[] = ['id' => $id, 'path' => [...$node['path'], $id]];
                        }
                    }
                }
            }

            if ($next === []) {
                break;
            }

            $parents = $pedigree->generation(array_column($next, 'id'), $depth + 1);
            $nodes = [];

            foreach ($next as $node) {
                $pet = $parents[$node['id']] ?? null;

                if ($pet !== null) {
                    $nodes[] = ['pet' => $pet, 'path' => $node['path']];
                }
            }
        }

        return [$colors, $toneCounts, $total];
    }

    /**
     * @param  array<string, int|float>  $weights
     * @return array<string, int>
     */
    private function normalize(array $weights): array
    {
        $total = array_sum($weights);
        $normalized = [];
        $fractions = [];

        foreach ($weights as $color => $weight) {
            $exact = $weight / $total * self::TOTAL_WEIGHT;
            $normalized[$color] = max(1, (int) floor($exact));
            $fractions[$color] = $exact - $normalized[$color];
        }

        $remaining = self::TOTAL_WEIGHT - array_sum($normalized);
        $colors = array_keys($normalized);
        usort($colors, static fn (string $first, string $second): int => ($fractions[$second] <=> $fractions[$first]) ?: strcmp($first, $second));

        for ($index = 0; $remaining > 0; $index++, $remaining--) {
            $normalized[$colors[$index % count($colors)]]++;
        }

        if ($remaining < 0) {
            $largest = $normalized;
            arsort($largest, SORT_NUMERIC);

            foreach ($largest as $color => $weight) {
                $reduction = min(-$remaining, $weight - 1);
                $normalized[$color] -= $reduction;
                $remaining += $reduction;

                if ($remaining === 0) {
                    break;
                }
            }
        }

        return $normalized;
    }
}
