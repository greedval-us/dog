<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\GameEventAdmissionRules;
use App\Modules\Pets\Calculators\GameEventTitleOpportunities;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;

final class GetTitleProgressEvents
{
    public function __construct(
        private RegulatedEventRules $rules,
        private GameEventTitleOpportunities $opportunities,
        private GameEventAdmissionRules $admission,
        private PetDecayCalculator $decay,
        private GetGameEventParticipation $participation,
    ) {}

    /**
     * @param  array<string,mixed>  $profile
     * @return list<array<string,mixed>>
     */
    public function candidates(User $owner, Pet $pet, array $profile, string $locale, CarbonImmutable $at): array
    {
        $events = GameEvent::query()->where('status', 'registration')->where('closes_at', '>', $at)
            ->where('rules->version', RegulatedEventSimulator::VERSION)
            ->whereIn('discipline', ['conformation', 'agility', 'nosework', 'canicross'])
            ->with(['entries' => fn (Relation $entries) => $entries->where('user_id', $owner->id)])
            ->orderBy('starts_at')->orderBy('id')->get();
        if ($events->isEmpty()) {
            return [];
        }
        $dog = clone $pet;
        $dog->loadExists('activeDiseaseEpisodes');
        $dog->advanceTo($at, $this->decay);
        $states = $dog->statePercentages(null);
        $participations = $this->participation->entries($owner->id, [$pet->id], array_values($events->all()));
        $candidates = [];
        foreach ($events as $event) {
            $regulation = $event->regulation();
            $ageMonths = $pet->ageMonthsAt($event->starts_at);
            $own = $event->discipline === 'conformation'
                ? $event->entries->firstWhere('pet_id', $pet->id) : $event->entries->first();
            $sameDog = $own !== null && $own->pet_id === $pet->id && $own->status === 'registered';
            $registeredDivision = $sameDog ? $this->rules->division($event->discipline, $regulation, $profile, $own->plan) : null;
            $participationReason = $this->participation->reason($owner->id, $pet->id, $event, $participations);
            foreach ($this->rules->entryOptions($event->discipline, $regulation, $profile, $ageMonths) as $option) {
                if (! $option['eligible']) {
                    continue;
                }
                $registered = $registeredDivision === $option['categoryKey'];
                $reasons = $this->admission->blockingReasons(GameEventDiscipline::from($event->discipline), [
                    'active' => $dog->isActive(), 'retired' => $dog->retired_at !== null,
                    'ageMonths' => $ageMonths, 'health' => $states['health'],
                    'hasDisease' => (bool) $dog->getAttribute('active_disease_episodes_exists'),
                    'energyPercentage' => $states['energy'], 'energy' => (float) $dog->energy,
                    'busy' => $dog->isBusy(), 'activityEndsAt' => $dog->activity_ends_at,
                ], ['startsAt' => $event->starts_at, 'closesAt' => $event->closes_at,
                    'energyCost' => (float) ($event->rules['energy_cost'] ?? 0),
                    'minimumMonths' => $this->rules->minimumMonths($event->discipline, $regulation, $option['plan'])]);
                $reason = isset($reasons[0]) ? __($reasons[0], [], $locale) : null;
                if ($reason === null && $participationReason !== null) {
                    $reason = __($participationReason, [
                        'pet_daily_limit' => (int) config('game-events.pet_daily_limit'), 'pet_rest_hours' => (int) config('game-events.pet_rest_hours'),
                    ], $locale);
                }
                if ($event->registration_opens_at->isAfter($at)) {
                    $reason = __('title_progress.reasons.not_open', [], $locale);
                } elseif ($own !== null && ! $registered) {
                    $reason = __('title_progress.reasons.'.($sameDog ? 'different_class' : 'already_entered'), [], $locale);
                } elseif (! $registered && $owner->coins < ($event->rules['fee'] ?? 0)) {
                    $reason = __('title_progress.reasons.coins', ['amount' => $event->rules['fee'] ?? 0], $locale);
                }
                $labels = EventRegulationData::option($option, $locale, $pet->dog);
                $candidates[] = [
                    'event' => $event, 'regulation' => $regulation, 'plan' => $option['plan'],
                    'classLabel' => $labels['label'], 'registered' => $registered,
                    'petId' => $pet->id, 'optionKey' => $option['key'],
                    'eligible' => $reason === null || $registered, 'reason' => $reason,
                    'codes' => $this->opportunities->codes($event->discipline, $regulation, $profile, $option['plan']),
                ];
            }
        }

        return $candidates;
    }
}
