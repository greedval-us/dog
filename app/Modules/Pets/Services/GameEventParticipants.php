<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\GameEventAdmissionRules;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\ShowGroupRules;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Queries\GetGameEventParticipation;
use App\Modules\Pets\Queries\GetShowGroup;
use App\Modules\Pets\Services\Events\GroupRingField;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class GameEventParticipants
{
    public function __construct(
        private PetDecayCalculator $decay,
        private GameEventAdmissionRules $admissionRules,
        private RegulatedEventRules $regulatedRules,
        private GetShowGroup $groups,
        private GetGameEventParticipation $participation,
    ) {}

    /**
     * The caller holds the event lock; owners and pets are locked in ascending order.
     *
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $previousPlan
     */
    public function lockRegistrationParticipants(User $user, GameEvent $event, int $anchorId, array $plan, array $previousPlan = []): User
    {
        if (! EventRegulationData::isGroupRing($event)) {
            return User::query()->lockForUpdate()->findOrFail($user->id);
        }
        $ids = [$anchorId];
        $key = EventRegulationData::isProgenyRing($event) ? 'offspring_ids' : 'member_ids';
        $maximum = $key === 'offspring_ids'
            ? $this->regulatedRules->offspringLimits()['max']
            : ShowGroupRules::MEMBER_LIMITS[$event->discipline]['max'] - 1;
        foreach ([$plan, $previousPlan] as $index => $selection) {
            $members = $selection[$key] ?? [];
            if (is_array($members) && array_is_list($members) && ($index === 1 || count($members) <= $maximum)
                && count(array_filter($members, static fn (mixed $id): bool => is_int($id) && $id > 0)) === count($members)) {
                $ids = [...$ids, ...$members];
            }
        }
        $ids = array_values(array_unique($ids));
        $initial = Pet::query()->whereIn('id', $ids)->get(['id', 'user_id'])->keyBy('id');
        $ownerIds = $initial->pluck('user_id')->filter()->push($user->id)->unique();
        $owners = User::query()->whereIn('id', $ownerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $pets = Pet::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'user_id']);
        foreach ($pets as $member) {
            if ($member->user_id !== $initial->get($member->id)?->user_id || ($member->user_id !== null && ! $owners->has($member->user_id))) {
                throw new GameEventUnavailable('events.errors.unavailable');
            }
        }

        return $owners->get($user->id) ?? throw new GameEventUnavailable('events.errors.unavailable');
    }

    public function reason(GameEvent $event, Pet $pet, CarbonImmutable $at, ?bool $reservedHere = null): ?string
    {
        $pet->advanceTo($at, $this->decay);
        $states = $pet->statePercentages(null);
        $hasDisease = $pet->relationLoaded('activeDiseaseEpisodes') ? $pet->activeDiseaseEpisodes->isNotEmpty() : $pet->activeDiseaseEpisodes()->exists();
        if (EventRegulationData::isGroupRing($event) && ($reservedHere ?? $this->groups->reservedHere($event, $pet))) {
            return ! $pet->isActive() || $pet->retired_at !== null ? 'events.errors.archived'
                : ($states['health'] < GameEventAdmissionRules::MINIMUM_HEALTH_PERCENT || $hasDisease ? 'events.errors.health' : null);
        }

        return $this->admissionRules->blockingReasons(EventRegulationData::isGroupRing($event) ? GameEventDiscipline::Conformation : GameEventDiscipline::from($event->discipline), [
            'active' => $pet->isActive(), 'retired' => $pet->retired_at !== null, 'ageMonths' => $pet->ageMonthsAt($event->starts_at),
            'health' => $states['health'], 'hasDisease' => $hasDisease,
            'energyPercentage' => $states['energy'], 'energy' => $pet->energy,
            'busy' => $pet->isBusy(), 'activityEndsAt' => $pet->activity_ends_at,
        ], [
            'startsAt' => $event->starts_at, 'closesAt' => EventRegulationData::isGroupRing($event) ? $event->starts_at : $event->closes_at, 'energyCost' => $event->rules['energy_cost'] ?? 0,
            ...($this->minimumAge($event)),
        ])[0] ?? null;
    }

    /** @return array{minimumMonths?:int} */
    private function minimumAge(GameEvent $event): array
    {
        if (EventRegulationData::isGroupRing($event)) {
            return ['minimumMonths' => 0];
        }
        if (! EventRegulationData::isRegulated($event)) {
            return [];
        }

        return ['minimumMonths' => $this->regulatedRules->minimumMonths($event->discipline, EventRegulationData::rules($event), [])];
    }

    /** @param list<int> $ids
     * @return Collection<int,GameEventEntry>
     */
    public function ringMembers(GameEvent $event, Pet $parent, array $ids, ?GameEvent $source = null, ?GroupRingField $field = null): Collection
    {
        $error = EventRegulationData::isProgenyRing($event) ? 'events.errors.progeny_entry' : 'events.errors.group_entry';
        $source ??= $field->source ?? $this->groups->source($event);
        if ($source === null || $source->status === 'cancelled') {
            throw new GameEventUnavailable($error);
        }
        $participantIds = [$parent->id, ...$ids];
        $entries = $field?->entries($participantIds) ?? $this->groups->entries($event, $participantIds);
        $entries->loadMissing('pet.activeDiseaseEpisodes');
        $final = $source->status === 'settled';
        $at = $final ? $this->groups->freezeAt($event, $source) : CarbonImmutable::now();
        $participationReasons = $field->blockingReasons ?? $this->participation->petBlockingReasons($participantIds, $event);
        $reserved = $field === null ? $this->groups->reservedTokens($event, $entries) : [];
        foreach ($participantIds as $id) {
            $individual = $entries->get($id);
            if ($individual === null || $individual->pet === null) {
                throw new GameEventUnavailable($error);
            }
            $reservedHere = $field?->reserved($individual->pet) ?? isset($reserved[$individual->pet->activity_token]);
            if (($reason = $this->groups->member($event, $individual, $final, $at, $reservedHere)['reason']) !== null) {
                throw new GameEventUnavailable($reason);
            }
            if (($reason = $this->reason($event, $individual->pet, $at, $reservedHere)) !== null) {
                throw new GameEventUnavailable($reason);
            }
            if (isset($participationReasons[$id])) {
                throw new GameEventUnavailable($participationReasons[$id]);
            }
        }
        if (! EventRegulationData::isProgenyRing($event)) {
            if (($reason = $this->groups->compositionReason($event, array_values($entries->pluck('pet')->all()), $field?->origins)) !== null) {
                throw new GameEventUnavailable($reason);
            }
            if ($field !== null) {
                if ($field->duplicate($parent->id, $participantIds)) {
                    throw new GameEventUnavailable('events.errors.group_duplicate');
                }

                return $entries;
            }
            $identity = $participantIds;
            sort($identity);
            $otherAnchors = $event->entries()->whereIn('pet_id', $ids)->where('pet_id', '!=', $parent->id)
                ->whereNotIn('status', ['cancelled', 'withdrawn'])->get(['pet_id', 'plan']);
            foreach ($otherAnchors as $other) {
                $otherIds = EventRegulationData::memberIds($event, $other->plan, $other->pet_id);
                sort($otherIds);
                if ($otherIds === $identity) {
                    throw new GameEventUnavailable('events.errors.group_duplicate');
                }
            }
        }

        return $entries;
    }
}
