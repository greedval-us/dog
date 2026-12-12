<?php

namespace App\Modules\Pets\Services;

use App\Models\BreedingListing;
use App\Models\DogWorkShift;
use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\PetSaleListing;
use App\Models\User;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Exceptions\PendingGameEventRegistration;
use App\Modules\Pets\Queries\GetPendingEventRegistrations;
use App\Modules\Players\Services\PlayerNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Internal lifecycle settlement and persistence; external modules use PetLifecycle. */
final class PetLifecycleSynchronization
{
    public function __construct(
        private PetDecayCalculator $decay,
        private PetHistoryRecorder $history,
        private PetCareCompletion $careCompletion,
        private GetPendingEventRegistrations $registrations,
        private PetBoarding $boarding,
        private PlayerNotifications $notifications,
    ) {}

    /** @return list<int> Care receipts settled before a possible lifecycle transition. */
    public function synchronizeOwner(User $user, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $thresholds = [];

        return DB::transaction(function () use ($user, $at, &$thresholds): array {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->assertCanAdvance($owner, $at);
            $pets = $owner->pets()->whereNull('surrendered_at')->whereNull('died_at')->orderBy('id')->lockForUpdate()->get();
            $completedCareIds = $this->boarding->cover($owner, $pets, $at, $thresholds);
            $expiredListingPetIds = [];
            foreach ($pets as $pet) {
                if ($pet->retired_at !== null || $pet->ageMonthsAt($at) >= PetAgeRules::BREEDING_MAXIMUM_MONTHS) {
                    $expiredListingPetIds[] = $pet->id;
                }
                if (($pet->boarding_periods ?? []) !== []) {
                    $completedCareId = $this->careCompletion->completeDue($owner, $pet, $at, $thresholds);
                    if ($completedCareId !== null) {
                        $completedCareIds[] = $completedCareId;
                    }
                    $pet->advanceTo($at, $this->decay);
                    $this->persist($pet);

                    continue;
                }
                $elapsed = clone $pet;
                $elapsed->advanceTo($at, $this->decay);
                if ($elapsed->archivedAt() === null && ! $elapsed->isDirty('retired_at')) {
                    continue;
                }
                $completedCareId = $this->careCompletion->completeDue($owner, $pet, $at, $thresholds);
                if ($completedCareId !== null) {
                    $completedCareIds[] = $completedCareId;
                }
                $pet->advanceTo($at, $this->decay);
                if ($pet->isDirty() || $pet->isBusy()) {
                    $this->persist($pet);
                }
            }

            if ($expiredListingPetIds !== []) {
                BreedingListing::query()->whereIn('pet_id', $expiredListingPetIds)->where('is_active', true)->update(['is_active' => false]);
            }

            return $completedCareIds;
        }, attempts: 3);
    }

    /** The caller holds the owner row lock in the transaction that will change gameplay state. */
    public function assertCanAdvance(User $owner, ?CarbonImmutable $at = null): void
    {
        $current = CarbonImmutable::now();
        $through = $at === null ? $current : max($at, $current);
        if ($this->registrations->handle($owner, $through)) {
            throw new PendingGameEventRegistration;
        }
    }

    /** The caller must hold the owner and pet row locks in that order. */
    public function persist(Pet $pet): void
    {
        $died = $pet->isDirty('died_at') && $pet->died_at !== null;
        $retiredAt = $pet->isDirty('retired_at') ? $pet->retired_at : null;
        $archivedAt = $pet->archivedAt();
        if ($archivedAt !== null) {
            PetSaleListing::query()->where('pet_id', $pet->id)->where('is_active', true)->update(['is_active' => false]);
            $pet->clearActivity();
            PetCareAction::query()->where('pet_id', $pet->id)->whereNull('completed_at')->whereNull('cancelled_at')
                ->update(['cancelled_at' => $archivedAt]);
            DogWorkShift::query()->where('pet_id', $pet->id)->whereNull('completed_at')->whereNull('cancelled_at')
                ->update(['cancelled_at' => $archivedAt]);
        }
        if ($archivedAt !== null || $retiredAt !== null) {
            BreedingListing::query()->where('pet_id', $pet->id)->where('is_active', true)->update(['is_active' => false]);
        }
        $pet->save();

        if ($died && $pet->user !== null) {
            $this->notifications->petDied($pet->user, $pet->id, $pet->name);
        }

        if ($archivedAt !== null) {
            $code = $pet->died_at === null ? 'life.surrender' : 'life.death';
            $this->history->record($pet, $code, $code.':'.$pet->id, $archivedAt, [
                'stage' => 'completed', 'automatic' => false,
                'changes' => [],
            ]);
        }
        if ($retiredAt !== null) {
            $this->history->record($pet, 'life.retirement', 'life.retirement:'.$pet->id.':'.$retiredAt->getTimestamp(), $retiredAt, [
                'stage' => 'completed', 'automatic' => false, 'changes' => [],
            ]);
        }
    }
}
