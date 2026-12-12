<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\PetSportRecord;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\SkillRules;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\GameEventAdmissionData;
use App\Modules\Pets\DTO\GameEventProtocol;
use App\Modules\Pets\DTO\PetCompetitionSnapshot;
use App\Modules\Pets\Enums\ExhibitionClass;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Queries\GetPetEventProfile;
use App\Modules\Pets\Queries\GetShowGroup;
use App\Modules\Pets\Services\Events\GroupRingField;
use Carbon\CarbonImmutable;

/**
 * @phpstan-import-type Plan from GameEventProtocol
 * @phpstan-import-type Gear from GameEventProtocol
 * @phpstan-import-type Snapshot from GameEventProtocol
 */
final class GameEventAdmission
{
    public function __construct(
        private PetDecayCalculator $decay,
        private SkillRules $skills,
        private GameEventEquipment $equipment,
        private GameEventParticipants $participants,
        private RegulatedEventRules $regulatedRules,
        private GetPetEventProfile $profiles,
        private GetShowGroup $groups,
    ) {}

    /**
     * The caller holds the event lock; owners and pets are locked in ascending order.
     *
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $previousPlan
     */
    public function lockRegistrationParticipants(User $user, GameEvent $event, int $anchorId, array $plan, array $previousPlan = []): User
    {
        return $this->participants->lockRegistrationParticipants($user, $event, $anchorId, $plan, $previousPlan);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<array-key, mixed>  $gearIds
     *
     * @throws GameEventUnavailable
     */
    public function prepare(User $user, GameEvent $event, Pet $pet, array $plan, array $gearIds, bool $lockGear = false, ?GroupRingField $field = null): GameEventAdmissionData
    {
        return new GameEventAdmissionData(
            $this->plan($event, $pet, $plan, $field),
            $this->gear($user, $event, $pet, $gearIds, $lockGear),
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return Plan
     */
    public function plan(GameEvent $event, Pet $pet, array $plan, ?GroupRingField $field = null): array
    {
        $stages = $plan['stages'] ?? [];
        $regulated = EventRegulationData::isRegulated($event);
        $stageCount = $regulated ? count($event->rules['stages'] ?? []) : 3;
        if (! is_array($stages) || ! array_is_list($stages) || $stageCount < 1 || $stageCount > 6 || count($stages) !== $stageCount) {
            throw new GameEventUnavailable('events.errors.plan');
        }
        $decisions = [];
        foreach ($stages as $stage) {
            if (! in_array($stage, ['careful', 'balanced', 'bold'], true)) {
                throw new GameEventUnavailable('events.errors.plan');
            }
            $decisions[] = $stage;
        }
        $result = ['stages' => $decisions];
        if ($regulated) {
            $regulation = EventRegulationData::rules($event);
            if (! $this->regulatedRules->validPlan($event->discipline, $regulation, $this->profiles->forRegistration($pet), $pet->ageMonthsAt($event->starts_at), $plan)) {
                throw new GameEventUnavailable('events.errors.qualification');
            }
            foreach (['exhibition_class', 'sport_class', 'program', 'test_type', 'handler_category'] as $key) {
                if (isset($plan[$key]) && is_string($plan[$key])) {
                    $result[$key] = $plan[$key];
                }
            }
        } elseif ($event->discipline === GameEventDiscipline::Conformation->value) {
            $available = ExhibitionClass::availableAt($pet->ageMonthsAt($event->starts_at));
            $class = $plan['exhibition_class'] ?? $available[0]->value ?? null;
            if (! is_string($class) || ! in_array(ExhibitionClass::tryFrom($class), $available, true)) {
                throw new GameEventUnavailable('events.errors.exhibition_class');
            }
            $result['exhibition_class'] = $class;
        } elseif (array_key_exists('exhibition_class', $plan)) {
            throw new GameEventUnavailable('events.errors.exhibition_class');
        }
        if (EventRegulationData::isGroupRing($event) && ! EventRegulationData::isProgenyRing($event)) {
            $ids = $plan['member_ids'] ?? [];
            if ($decisions !== array_fill(0, $stageCount, 'balanced')) {
                throw new GameEventUnavailable('events.errors.plan');
            }
            sort($ids);
            $result['member_ids'] = $ids;
            $this->participants->ringMembers($event, $pet, $ids, field: $field);
        }
        if (GameEventDiscipline::from($event->discipline)->isDocumentary()) {
            $ids = $plan['offspring_ids'] ?? [];
            if (! is_array($ids) || ! array_is_list($ids) || ! $this->regulatedRules->allowsOffspringCount(count($ids))
                || count(array_unique($ids)) !== count($ids) || count(array_filter($ids, fn ($id): bool => is_int($id) && $id > 0)) !== count($ids)) {
                throw new GameEventUnavailable('events.errors.offspring');
            }
            $children = $field?->offspringCount($pet, $ids) ?? Pet::query()->whereIn('id', $ids)->where('dog_id', $pet->dog_id)
                ->where(fn ($query) => $query->where('father_id', $pet->id)->orWhere('mother_id', $pet->id))->count();
            if ($children !== count($ids)) {
                throw new GameEventUnavailable('events.errors.offspring');
            }
            sort($ids);
            $result['offspring_ids'] = $ids;
            if (EventRegulationData::isGroupRing($event)) {
                if ($decisions !== array_fill(0, $stageCount, 'balanced')) {
                    throw new GameEventUnavailable('events.errors.plan');
                }
                $this->participants->ringMembers($event, $pet, $ids, field: $field);
            }
        }

        return $result;
    }

    public function reason(GameEvent $event, Pet $pet, CarbonImmutable $at, ?bool $reservedHere = null): ?string
    {
        return $this->participants->reason($event, $pet, $at, $reservedHere);
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<Gear>
     */
    public function gear(User $user, GameEvent $event, Pet $pet, array $ids, bool $lock = false): array
    {
        return $this->equipment->prepare($user, $event, $pet, $ids, $lock);
    }

    /** @param Plan|null $plan */
    public function division(GameEvent $event, Pet $pet, ?array $plan = null): string
    {
        if (EventRegulationData::isRegulated($event)) {
            return $this->regulatedRules->division($event->discipline, EventRegulationData::rules($event), $this->profiles->forRegistration($pet), $plan ?? []);
        }
        if ($event->discipline === GameEventDiscipline::Conformation->value) {
            $class = $plan['exhibition_class'] ?? ExhibitionClass::availableAt($pet->ageMonthsAt($event->starts_at))[0]->value ?? null;
            if ($class === null) {
                throw new GameEventUnavailable('events.errors.exhibition_class');
            }

            return $class.':breed-'.$pet->dog_id.':'.$pet->sex->value;
        }
        $tier = PetSportRecord::query()->where('pet_id', $pet->id)->where('discipline', $event->discipline)->value('tier') ?? 0;
        $class = ['novice', 'open', 'champion'][min(2, (int) $tier)];
        $group = GameEventDiscipline::from($event->discipline)->divisionGroup($pet->size->value, $pet->dog_id);

        return $class.':'.$group;
    }

    /**
     * @param  Plan  $plan
     * @param  list<Gear>  $gear
     * @param  array<string,mixed>|null  $profile
     * @return Snapshot
     */
    public function snapshot(GameEvent $event, Pet $pet, array $plan, array $gear, ?array $profile = null, ?GroupRingField $field = null): array
    {
        $pet->loadMissing(['dog', 'skills', 'sportRecords']);
        $offspring = [];
        $members = [];
        if (EventRegulationData::isDocumentary($event)) {
            $children = Pet::query()->whereIn('id', $plan['offspring_ids'] ?? throw new GameEventUnavailable('events.errors.offspring'))->orderBy('id')
                ->with(['titles' => fn ($query) => $query->reorder()->orderBy('id')->select(['pet_id', 'discipline', 'frequency', 'code'])])->get();
            foreach ($children as $child) {
                $offspring[] = [
                    'id' => $child->id, 'name' => $child->name, 'exterior' => $child->exterior ?? [],
                    'titles' => array_values($child->titles->map(fn (PetTitle $title): array => $title->only(['discipline', 'frequency', 'code']))->all()),
                ];
            }
        }
        if (EventRegulationData::isGroupRing($event)) {
            $source = $field->source ?? $this->groups->source($event) ?? throw new GameEventUnavailable('events.errors.progeny_entry');
            $frozenMembers = $field?->frozenMembers() ?? $this->groups->frozenMembers($event);
            $ids = $plan[EventRegulationData::isProgenyRing($event) ? 'offspring_ids' : 'member_ids'] ?? [];
            $entries = $field?->entries([$pet->id, ...$ids]) ?? $this->participants->ringMembers($event, $pet, $ids, $source);
            $entries->loadMissing(['pet.dog', 'pet.skills', 'pet.sportRecords']);
            $freezeAt = $this->groups->freezeAt($event, $source);
            foreach ($entries as $individual) {
                $member = $individual->pet ?? throw new GameEventUnavailable('events.errors.progeny_entry');
                $member->advanceTo($freezeAt, $this->decay);
                $members[] = $frozenMembers[$member->id] ?? [...PetCompetitionSnapshot::fromPet($member, $this->skills, 'conformation'),
                    'id' => $member->id, 'exhibition_class' => $individual->plan['exhibition_class'], 'grade' => $individual->result['grade'],
                    'gear' => $individual->snapshot['gear'] ?? [], 'modifiers' => $individual->snapshot['modifiers'] ?? [],
                    'age_months' => $member->ageMonthsAt($event->starts_at), 'show_entry_id' => $individual->id];
                if (EventRegulationData::isProgenyRing($event) && $member->id !== $pet->id) {
                    $offspring[] = ['id' => $member->id, 'name' => $member->name, 'exterior' => $member->exterior ?? [], 'titles' => []];
                }
            }
        }

        return [
            ...PetCompetitionSnapshot::fromPet($pet, $this->skills, $event->discipline),
            'age_months' => $pet->ageMonthsAt($event->starts_at), 'sex' => $pet->sex->value,
            'exhibition_class' => $plan['exhibition_class'] ?? null,
            'gear' => $gear, 'modifiers' => CompetitionAmmunitionRules::combinedModifiers($gear), 'offspring' => $offspring,
            ...($members !== [] ? ['members' => $members] : []),
            ...(EventRegulationData::isRegulated($event) ? [
                'profile' => $profile ?? $this->profiles->forPet($pet), 'regulation' => EventRegulationData::rules($event),
                ...($event->discipline === 'nosework' ? ['nosework_time_limit' => $this->regulatedRules->noseworkTimeLimit(EventRegulationData::rules($event), $plan)] : []),
                ...($event->discipline === 'conformation' ? ['show_presentation_multipliers' => $this->regulatedRules->showPresentationMultipliers($event->rules)] : []),
            ] : []),
        ];
    }
}
