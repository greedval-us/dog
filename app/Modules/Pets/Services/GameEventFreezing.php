<?php

namespace App\Modules\Pets\Services;

use App\Models\DogWorkShift;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\User;
use App\Modules\Inventory\Services\InventoryConsumption;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\GameEventAdmissionData;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Pets\Enums\PetActivity;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Queries\GetPetEventProfile;
use App\Modules\Pets\Queries\GetShowGroup;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Services\PlayerWallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final class GameEventFreezing
{
    public function __construct(
        private GameEventAdmission $admission,
        private PetLifecycleSynchronization $lifecycle,
        private PetDecayCalculator $decay,
        private InventoryConsumption $inventory,
        private PlayerWallet $wallet,
        private PetCareCompletion $careCompletion,
        private DogWorkCompletion $workCompletion,
        private GameEventRandomness $randomness,
        private GetShowGroup $groups,
        private GetPetEventProfile $profiles,
        private GameEventVirtualFinalists $virtualFinalists,
    ) {}

    /**
     * The processor owns the transaction and holds event, owner and pet locks.
     *
     * @param  Collection<int, GameEventEntry>  $entries
     * @param  Collection<int, User>  $owners
     * @param  Collection<int, Pet>  $pets
     * @param  array<string, int>  $thresholds  Care draws retained across transaction retries.
     */
    public function freeze(GameEvent $event, Collection $entries, Collection $owners, Collection $pets, CarbonImmutable $at, array &$thresholds): void
    {
        $physical = ! EventRegulationData::isDocumentary($event);
        $source = EventRegulationData::isGroupRing($event) ? $this->groups->source($event) : null;
        $closedAt = $source === null ? $event->closes_at : $this->groups->freezeAt($event, $source);
        $registered = $entries->where('status', 'registered');
        $profiles = [];
        if (EventRegulationData::isRegulated($event)) {
            $competitors = $pets->only($registered->where('is_npc', false)->pluck('pet_id')->filter()->all());
            $profiles = $this->profiles->forPets($competitors->all());
        }
        foreach ($registered as $entry) {
            if ($entry->is_npc) {
                $entry->update(['status' => 'frozen']);

                continue;
            }
            $owner = $owners->get($entry->user_id);
            $pet = $pets->get($entry->pet_id);
            if ($owner !== null && $owner->status === PlayerStatus::Active && $pet !== null && $physical) {
                $this->completePriorActivity($owner, $pet, $closedAt, $thresholds);
                if (EventRegulationData::isGroupRing($event)) {
                    foreach (array_diff(EventRegulationData::memberIds($event, $entry->plan, $entry->pet_id), [$entry->pet_id]) as $id) {
                        $child = $pets->get($id);
                        $childOwner = $child === null ? null : $owners->get($child->user_id);
                        if ($child !== null && $childOwner !== null) {
                            $this->completePriorActivity($childOwner, $child, $closedAt, $thresholds);
                        }
                    }
                }
            }
            $reason = $owner === null || $owner->status !== PlayerStatus::Active || $pet === null || $pet->user_id !== $owner->id
                ? 'events.errors.unavailable' : $this->admission->reason($event, $pet, $closedAt);
            if ($reason === null && $physical && $pet->isBusy() && ! (EventRegulationData::isGroupRing($event) && $this->groups->reservedHere($event, $pet))) {
                $reason = 'events.errors.busy';
            }
            $preparation = null;
            if ($reason === null) {
                try {
                    $preparation = $this->admission->prepare($owner, $event, $pet, $entry->plan, $entry->gear_ids, lockGear: true);
                } catch (GameEventUnavailable $exception) {
                    $reason = $exception->getMessage();
                }
            }
            if ($reason !== null || $owner === null || $pet === null) {
                $this->withdraw($entry, $owner, $reason ?? 'events.errors.unavailable', $at, $pet);

                continue;
            }
            $this->freezeEntry($event, $entry, $owner, $pet, $preparation, $profiles[$pet->id] ?? null);
            if (EventRegulationData::isGroupRing($event)) {
                foreach (array_diff(EventRegulationData::memberIds($event, $entry->plan, $entry->pet_id), [$entry->pet_id]) as $id) {
                    if (($child = $pets->get($id)) !== null) {
                        $this->reserveRingMember($event, $entry, $child, $closedAt);
                    }
                }
            }
        }

        if ($source?->status === 'settled') {
            $target = $this->randomness->rosterTarget($event->seed, (int) ($event->rules['field_size'] ?? 8));
            $admitted = $entries->where('is_npc', false)->where('status', 'frozen')->count();
            if ($admitted < $target) {
                $this->virtualFinalists->fill($event, $source, $target - $admitted);
            }
        }
        if (! EventRegulationData::isRegulated($event) && $event->discipline !== GameEventDiscipline::Conformation->value) {
            $groups = $event->entries()->where('is_npc', false)->where('status', 'frozen')->orderBy('id')->get()->groupBy('division');
            foreach ($groups as $humans) {
                foreach ($humans->slice($event->rules['field_size']) as $entry) {
                    $this->withdraw($entry, $owners->get($entry->user_id), 'events.errors.full', $at, $pets->get($entry->pet_id));
                }
            }
        }
        $event->status = $event->entries()->where('status', 'frozen')->exists() ? 'frozen' : 'cancelled';
        $event->save();
    }

    /** @param array<string, int> $thresholds */
    private function completePriorActivity(User $owner, Pet $pet, CarbonImmutable $closedAt, array &$thresholds): void
    {
        $care = PetCareAction::query()->where('pet_id', $pet->id)->where('activity_token', $pet->activity_token)
            ->whereNull('completed_at')->whereNull('cancelled_at')->where('ends_at', '<=', $closedAt)->lockForUpdate()->first();
        if ($care !== null) {
            $this->careCompletion->complete($owner, $pet, $care, $closedAt, $thresholds);
        }
        $shift = DogWorkShift::query()->where('pet_id', $pet->id)->where('activity_token', $pet->activity_token)
            ->whereNull('completed_at')->whereNull('cancelled_at')->where('ends_at', '<=', $closedAt)->lockForUpdate()->first();
        if ($shift !== null) {
            $this->workCompletion->complete($owner, $pet, $shift, $closedAt);
            $pet->refresh();
        }
        $pet->advanceTo($closedAt, $this->decay);
        if ($pet->archivedAt() !== null) {
            $this->lifecycle->persist($pet);
        }
    }

    /** @param array<string,mixed>|null $profile */
    private function freezeEntry(GameEvent $event, GameEventEntry $entry, User $owner, Pet $pet, GameEventAdmissionData $preparation, ?array $profile): void
    {
        if ($event->discipline === GameEventDiscipline::Conformation->value || EventRegulationData::isRegulated($event)) {
            $entry->division = $this->admission->division($event, $pet, $preparation->plan);
            $entry->plan = $preparation->plan;
        }
        $entry->snapshot = $this->admission->snapshot($event, $pet, $preparation->plan, $preparation->gear, $profile);
        $entry->status = 'frozen';
        $entry->save();
        foreach ($preparation->gear as $item) {
            $this->inventory->handle($owner, $item['id'], $this->randomness->token($event->seed.':usage:'.$entry->id.':'.$item['id']));
        }
        $discipline = GameEventDiscipline::from($event->discipline);
        if (! EventRegulationData::isDocumentary($event)) {
            if (EventRegulationData::isGroupRing($event)) {
                $this->reserveRingMember($event, $entry, $pet, $this->groups->freezeAt($event));

                return;
            }
            $pet->energy = max(0, $pet->energy - $event->rules['energy_cost']);
            $pet->activity = $discipline->isExhibition() ? PetActivity::Exhibition : PetActivity::Competition;
            $pet->activity_token = $entry->operation_token;
            $pet->activity_started_at = $event->closes_at;
            $pet->activity_ends_at = $event->ends_at;
            $pet->save();
        }
    }

    private function reserveRingMember(GameEvent $event, GameEventEntry $entry, Pet $pet, CarbonImmutable $at): void
    {
        if ($this->groups->reservedHere($event, $pet)) {
            return;
        }
        $pet->energy = max(0, $pet->energy - $event->rules['energy_cost']);
        $pet->activity = PetActivity::Exhibition;
        $pet->activity_token = $entry->operation_token;
        $pet->activity_started_at = $at;
        $pet->activity_ends_at = $event->ends_at;
        $pet->save();
    }

    private function withdraw(GameEventEntry $entry, ?User $owner, string $reason, CarbonImmutable $at, ?Pet $pet): void
    {
        if ($owner !== null && $entry->fee > 0) {
            $this->wallet->change($owner, 'coins', $entry->fee, 'event-entry:'.$entry->id.':refund', 'event_refund');
        }
        $entry->update(['status' => 'withdrawn', 'refunded_at' => $at, 'result' => ['reason' => $reason]]);
        if ($pet !== null && $pet->activity_token === $entry->operation_token) {
            $pet->clearActivity();
            $pet->save();
        }
    }
}
