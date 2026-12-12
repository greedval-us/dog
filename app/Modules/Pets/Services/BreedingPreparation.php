<?php

namespace App\Modules\Pets\Services;

use App\Models\Pet;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Pets\Enums\PetStat;
use App\Modules\Pets\Exceptions\BreedingUnavailable;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Generators\PuppyGenerator;
use App\Modules\Pets\Queries\BreedingEligibility;
use App\Modules\Pets\Queries\BreedingPedigree;
use App\Modules\Pets\Queries\GetInheritedCoatWeights;
use Carbon\CarbonImmutable;
use Random\Randomizer;

/**
 * @phpstan-import-type Offspring from PuppyGenerator
 *
 * @phpstan-type LitterRoll array{puppies: list<Offspring>, sirePuppyIndex: int}
 */
final class BreedingPreparation
{
    public function __construct(
        private BreedingEligibility $eligibility,
        private PuppyGenerator $generator,
        private Randomizer $randomizer,
        private GetInheritedCoatWeights $coatWeights,
        private PetDecayCalculator $states,
        private PetEventReservation $reservations,
    ) {}

    /**
     * @param  array<string, LitterRoll>  $rolls  Retained only across retries of this transaction.
     * @return array{father:Pet, mother:Pet, snapshots:array<string,mixed>, puppies:list<Offspring>, sirePuppyIndex:int}
     */
    public function prepare(Pet $own, Pet $other, bool $systemPartner, CarbonImmutable $at, array &$rolls): array
    {
        $own->advanceTo($at, $this->states);
        if (! $systemPartner) {
            $other->advanceTo($at, $this->states);
        }
        foreach ([[$own, false], [$other, $systemPartner]] as [$pet, $system]) {
            if (! $system) {
                try {
                    $this->reservations->assertAvailable($pet, $at, $at->addSecond());
                } catch (PetUnavailable) {
                    throw new BreedingUnavailable('breeding.errors.unavailable');
                }
            }
            $reason = $this->eligibility->reason($pet, $at, $system);
            if ($reason !== null) {
                throw new BreedingUnavailable($reason);
            }
        }
        if ($own->dog_id !== $other->dog_id || $own->sex === $other->sex || $own->id === $other->id || ! $own->is_purebred || ! $other->is_purebred) {
            throw new BreedingUnavailable('breeding.errors.incompatible');
        }
        $pedigree = new BreedingPedigree;
        if ($this->eligibility->related($own, $other, $pedigree)) {
            throw new BreedingUnavailable('breeding.errors.related');
        }
        $father = $own->sex === PetSex::Male ? $own : $other;
        $mother = $own->sex === PetSex::Female ? $own : $other;
        $weights = $this->coatWeights->handle($father, $mother, $pedigree);
        if ($weights === [] || array_sum($weights) < 1) {
            throw new BreedingUnavailable('breeding.errors.unavailable');
        }
        $fatherStats = $this->stats($father);
        $motherStats = $this->stats($mother);
        $rollKey = hash('sha256', serialize([$fatherStats, $motherStats, $weights, $father->exterior, $mother->exterior]));
        if (! isset($rolls[$rollKey])) {
            $puppies = $this->generator->generate($fatherStats, $motherStats, $weights, $father->exterior, $mother->exterior);
            $rolls[$rollKey] = ['puppies' => $puppies, 'sirePuppyIndex' => $this->randomizer->getInt(0, count($puppies) - 1)];
        }
        $breederKey = $mother->user_id === null ? 'system:'.$mother->id : 'player:'.$mother->user_id;
        $kennelName = $mother->user_id === null ? 'DogLive System #'.$mother->id : 'DogLive #'.$mother->user_id;

        return [
            'father' => $father,
            'mother' => $mother,
            'snapshots' => [
                'father' => $fatherStats,
                'mother' => $motherStats,
                'colors' => $weights,
                'sirePuppyIndex' => $rolls[$rollKey]['sirePuppyIndex'],
                'exterior' => ['father' => $father->exterior, 'mother' => $mother->exterior],
                'breeding_origin' => ['breeder_key' => $breederKey, 'kennel_key' => $breederKey, 'kennel_name' => $kennelName],
            ],
            ...$rolls[$rollKey],
        ];
    }

    /** @return array<string, array{value:int,potential:int}> */
    private function stats(Pet $pet): array
    {
        $stats = [];
        foreach (PetStat::cases() as $stat) {
            $stats[$stat->value] = ['value' => (int) $pet->getAttribute($stat->value), 'potential' => (int) $pet->getAttribute($stat->potentialColumn())];
        }

        return $stats;
    }
}
