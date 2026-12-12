<?php

namespace App\Modules\Pets\Queries;

use App\Models\Pet;
use App\Modules\Pets\Calculators\PetAgeRules;
use Carbon\CarbonImmutable;

final class BreedingEligibility
{
    public function reason(Pet $pet, CarbonImmutable $at, bool $system = false): ?string
    {
        if ($pet->health <= 0) {
            return 'breeding.errors.unhealthy';
        }

        if (! $pet->is_purebred) {
            return 'breeding.errors.incompatible';
        }

        if ($pet->getAttribute('active_disease_episodes_exists') ?? $pet->activeDiseaseEpisodes()->exists()) {
            return 'breeding.errors.unhealthy';
        }

        if (! $system && $pet->archivedAt() !== null) {
            return 'breeding.errors.archived';
        }

        if (! $system && ($pet->retired_at !== null || $pet->ageMonthsAt($at) >= PetAgeRules::BREEDING_MAXIMUM_MONTHS)) {
            return 'breeding.errors.retired';
        }

        if ($pet->isBusy()) {
            return 'breeding.errors.busy';
        }

        if (! $system && $pet->ageMonthsAt($at) < PetAgeRules::BREEDING_MINIMUM_MONTHS) {
            return 'breeding.errors.young';
        }

        if ($pet->breeding_available_at !== null && $at->lessThan($pet->breeding_available_at)) {
            return 'breeding.errors.cooldown';
        }

        return null;
    }

    public function related(Pet $first, Pet $second, ?BreedingPedigree $pedigree = null): bool
    {
        if ($first->id === $second->id) {
            return true;
        }

        $firstParents = array_filter([$first->father_id, $first->mother_id]);
        $secondParents = array_filter([$second->father_id, $second->mother_id]);

        if (array_intersect($firstParents, $secondParents) !== []) {
            return true;
        }

        $frontier = array_fill_keys([...$firstParents, ...$secondParents], true);
        $visited = [];
        $pedigree ??= new BreedingPedigree;
        $depth = 2;

        while ($frontier !== []) {
            // Finding either root proves direct ancestry or a cycle involving that root.
            if (isset($frontier[$first->id]) || isset($frontier[$second->id])) {
                return true;
            }

            $visited += $frontier;
            $parents = $pedigree->generation(array_keys($frontier), $depth++);
            $frontier = [];

            foreach ($parents as $parent) {
                foreach (array_filter([$parent->father_id, $parent->mother_id]) as $id) {
                    if (! isset($visited[$id])) {
                        $frontier[$id] = true;
                    }
                }
            }
        }

        return false;
    }
}
