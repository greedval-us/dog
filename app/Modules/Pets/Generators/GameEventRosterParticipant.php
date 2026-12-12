<?php

namespace App\Modules\Pets\Generators;

use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\CanicrossKit;
use App\Modules\Pets\Calculators\PetEventProfileRules;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Enums\GameEventDiscipline;

/**
 * @phpstan-import-type BreedProfile from PetEventProfileRules
 *
 * @phpstan-type Breed array{id:int, code:string, size:string, profile:BreedProfile}
 */
final class GameEventRosterParticipant
{
    public function __construct(
        private GameEventNpcGenerator $dogs,
        private PetEventProfileRules $profiles,
        private RegulatedEventRules $regulations,
    ) {}

    /**
     * @param  array<string,mixed>  $rules
     * @param  Breed  $breed
     * @return array{division:string,plan:array<string,mixed>,snapshot:array<string,mixed>}|null
     */
    public function generate(string $discipline, array $rules, string $seed, int $index, array $breed, int $eventId): ?array
    {
        $key = $seed.':roster:'.$index;
        $identity = EventEntrantNames::fromSeed($seed, $index);
        $sex = $index % 2 === 0 ? 'male' : 'female';
        $regulation = $rules['regulation'] ?? [];
        $regulated = ($rules['version'] ?? 0) === RegulatedEventSimulator::VERSION;
        $family = null;
        $age = 36;
        if ($regulated && $discipline === 'conformation') {
            $family = GameEventShowFamily::member($eventId, $index);
            $familyNumber = intdiv($index, GameEventShowFamily::SIZE);
            $identity['owner_name'] = EventEntrantNames::fromSeed($seed, $familyNumber * GameEventShowFamily::SIZE)['owner_name'];
            $sex = ($index + $familyNumber) % 2 === 0 ? 'male' : 'female';
            $age = $family['parent_id'] === null ? 60 : 24;
        }
        $profile = [
            ...$this->profiles->initialSnapshot($key, $sex, true, $breed['profile'], ['registered' => true]),
            'breed_id' => $breed['id'], 'breed_code' => $breed['code'], 'sex' => $sex, 'size' => $breed['size'],
            'pedigree_complete' => true, 'has_nkp' => $breed['profile']['club_system'] === 'nkp',
            'agility_level' => 1, 'agility_available_levels' => [1],
            'nosework_tests' => ['pr1' => ['birch']], 'nosework_levels' => ['pr1' => 0],
        ];
        $plan = ['stages' => array_fill(0, count($rules['stages']), 'balanced')];
        if ($discipline === 'conformation') {
            $plan['exhibition_class'] = 'open';
        }
        if ($regulated) {
            $option = null;
            foreach ($this->regulations->entryOptions($discipline, $regulation, $profile, $age) as $candidate) {
                if ($candidate['eligible'] && ($candidate['plan']['exhibition_class'] ?? 'open') === 'open') {
                    $option = $candidate;
                    break;
                }
            }
            if ($option === null) {
                return null;
            }
            $plan = [...$option['plan'], 'stages' => $plan['stages']];
            $division = $option['categoryKey'];
        } else {
            $division = $discipline === 'conformation'
                ? 'open:breed-'.$breed['id'].':'.$sex
                : 'novice:'.GameEventDiscipline::from($discipline)->divisionGroup($breed['size'], $breed['id']);
        }
        $reference = ['breed' => $breed['code'], 'breed_id' => $breed['id'], 'size' => $breed['size'],
            'age_months' => $age, 'sex' => $sex, 'exhibition_class' => $plan['exhibition_class'] ?? null];
        if ($regulated) {
            $reference['profile'] = $profile;
            $reference['regulation'] = $regulation;
            if ($discipline === 'nosework') {
                $reference['nosework_time_limit'] = $this->regulations->noseworkTimeLimit($regulation, $plan);
            }
            if ($discipline === 'conformation') {
                $reference['show_presentation_multipliers'] = $this->regulations->showPresentationMultipliers($rules);
            }
        }
        $snapshot = $this->dogs->generate($reference, $division, $key, $index, $identity['name'],
            $discipline === 'progeny' ? $this->regulations->offspringLimits()['min'] : 0);
        if ($family !== null) {
            $snapshot['show_family'] = $family;
            $snapshot['offspring'] = [];
        }
        if ($discipline === 'canicross') {
            $snapshot['gear'] = CanicrossKit::forSize($breed['size']);
            $snapshot['modifiers'] = CompetitionAmmunitionRules::combinedModifiers($snapshot['gear']);
        }

        return ['division' => $division, 'plan' => $plan, 'snapshot' => [...$snapshot, ...$identity]];
    }
}
