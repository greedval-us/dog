<?php

namespace App\Modules\Pets\Queries;

use App\Models\Pet;

/** A single pair evaluation shares the nearest ancestors between kinship and coat calculations. */
final class BreedingPedigree
{
    public const int COAT_GENERATIONS = 3;

    /** @var array<int, Pet> */
    private array $ancestors = [];

    /**
     * @param  array<int, int>  $ids
     * @return array<int, Pet>
     */
    public function generation(array $ids, int $depth): array
    {
        $requested = array_fill_keys($ids, true);
        $missing = array_diff_key($requested, $this->ancestors);
        $found = array_intersect_key($this->ancestors, $requested);
        if ($missing === []) {
            return $found;
        }

        $columns = ['id', 'father_id', 'mother_id'];
        if ($depth <= self::COAT_GENERATIONS) {
            $columns[] = 'coat_color';
        }
        $parents = Pet::query()->whereKey(array_keys($missing))->get($columns)->keyBy('id')->all();
        if ($depth <= self::COAT_GENERATIONS) {
            $this->ancestors += $parents;
        }

        return $found + $parents;
    }
}
