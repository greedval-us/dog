<?php

namespace App\Modules\Pets\Queries;

use App\Models\PetTitle;
use App\Models\Puppy;
use App\Modules\Pets\DTO\PetTitleData;

/**
 * @phpstan-import-type Title from PetTitleData
 *
 * @phpstan-type ParentTitles array<int, list<Title>>
 */
final class GetPuppyParentTitles
{
    /**
     * @param  iterable<Puppy>  $puppies
     * @return ParentTitles
     */
    public function handle(iterable $puppies, string $locale): array
    {
        $titles = [];
        foreach ($puppies as $puppy) {
            $titles[$puppy->father_id] = [];
            $titles[$puppy->mother_id] = [];
        }
        if ($titles === []) {
            return [];
        }

        $awards = PetTitle::query()->whereIn('pet_id', array_keys($titles))
            ->orderByDesc('awarded_at')->orderByDesc('id')->get();
        foreach ($awards as $award) {
            $titles[$award->pet_id][] = PetTitleData::fromTitle($award, $locale);
        }

        return $titles;
    }
}
