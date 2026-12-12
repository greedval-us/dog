<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Modules\Pets\Calculators\GameEventAdmissionRules;
use App\Modules\Pets\Calculators\GameEventPerformance;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\SkillRules;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\GameEventDivisionData;
use App\Modules\Pets\DTO\PetCompetitionSnapshot;
use App\Modules\Pets\Enums\ExhibitionClass;
use App\Modules\Pets\Enums\GameEventDiscipline;

final class GetEventPreparation
{
    public function __construct(
        private SkillRules $skills,
        private GameEventPerformance $performance,
        private GameEventAdmissionRules $admissionRules,
        private RegulatedEventRules $regulatedRules,
    ) {}

    /** @return array<string, mixed> */
    public function handle(Pet $pet, GameEvent $event, string $locale, ?string $participationReason, ?string $eligibleDivision): array
    {
        $performanceDiscipline = $event->isGroupRing() ? 'conformation' : $event->discipline;
        $snapshot = PetCompetitionSnapshot::fromPet($pet, $this->skills, $performanceDiscipline);
        $preparation = $this->performance->preparation($performanceDiscipline, $snapshot);
        $kind = GameEventDiscipline::from($performanceDiscipline);
        $states = $snapshot['states'];
        $reasons = $this->admissionRules->blockingReasons($kind, [
            'active' => $pet->isActive(), 'retired' => $pet->retired_at !== null, 'ageMonths' => $pet->ageMonthsAt($event->starts_at),
            'health' => $states['health'], 'hasDisease' => (bool) $pet->getAttribute('active_disease_episodes_exists'),
            'energyPercentage' => $states['energy'], 'energy' => $pet->energy,
            'busy' => $pet->isBusy(), 'activityEndsAt' => $pet->activity_ends_at,
        ], [
            'startsAt' => $event->starts_at, 'closesAt' => $event->isGroupRing() ? $event->starts_at : $event->closes_at, 'energyCost' => $event->rules['energy_cost'] ?? 0,
            ...($event->isRegulated() ? [
                'minimumMonths' => $event->isGroupRing() ? 0 : $this->regulatedRules->minimumMonths($event->discipline, $event->regulation(), []),
            ] : []),
        ]);
        $tier = (int) ($pet->sportRecords->firstWhere('discipline', $event->discipline)->tier ?? 0);
        $division = ['novice', 'open', 'champion'][min(2, $tier)].':'.$kind->divisionGroup($pet->size->value, $pet->dog_id);
        if ($kind === GameEventDiscipline::Conformation) {
            $class = ExhibitionClass::availableAt($pet->ageMonthsAt($event->starts_at))[0]->value ?? 'unavailable';
            $division = $class.':breed-'.$pet->dog_id.':'.$pet->sex->value;
        }
        if ($event->isGroupRing()) {
            $division = $event->discipline.':breed-'.$pet->dog_id;
        } elseif ($event->isRegulated()) {
            if ($eligibleDivision !== null) {
                $division = $eligibleDivision;
            } else {
                $reasons[] = 'events.errors.qualification';
            }
        }
        $stageKeys = array_values($event->rules['stages']);
        $weights = $event->rules['stage_weights'] ?? null;
        if ($participationReason !== null) {
            $reasons[] = $participationReason;
        }

        return [
            ...$preparation,
            'stats' => $snapshot['stats'], 'potentials' => $snapshot['potentials'], 'skills' => $snapshot['skills'],
            'pedigree' => $snapshot['pedigree'], 'divisionLabel' => GameEventDivisionData::label($division, $locale, $pet->dog),
            'blockingReasons' => array_map(fn (string $reason): string => EventRegulationData::admissionMessage($reason, $locale), $reasons),
            'stages' => array_map(fn (int $index, string $key): array => [
                'key' => $key,
                'weights' => $this->performance->stageWeights($performanceDiscipline, $event->discipline === 'agility' ? $index % 3 : min(2, $index), $weights),
                'quality' => round($this->performance->stageQuality($performanceDiscipline, $snapshot['stats'], $snapshot['skills'], $event->discipline === 'agility' ? $index % 3 : min(2, $index), $weights) * $preparation['careMultiplier'], 2),
            ], array_keys($stageKeys), $stageKeys),
        ];
    }
}
