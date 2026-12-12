<?php

namespace App\Modules\Pets\Services;

use App\Models\BreedingListing;
use App\Models\DogWorkShift;
use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\PetSaleListing;
use App\Models\User;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Calculators\PetHistoryRules;
use App\Modules\Pets\Calculators\PetLifecycleCalculator;
use App\Modules\Pets\DTO\PetLifecycleSnapshot;
use App\Modules\Pets\Exceptions\PendingGameEventRegistration;
use App\Modules\Pets\Queries\GetPendingEventRegistrations;
use App\Modules\Players\Services\PlayerNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Internal lifecycle settlement and persistence; external modules use PetLifecycle. */
final class PetLifecycleSynchronization
{
    public function __construct(
        private PetLifecycleCalculator $calculator,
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
            $pets = $owner->pets()->chaperone('user')->whereNull('surrendered_at')->whereNull('died_at')
                ->orderBy('id')->lockForUpdate()->get();
            $completedCareIds = $this->boarding->cover($owner, $pets, $at, $thresholds);
            $expiredListingPetIds = [];
            foreach ($pets as $pet) {
                if ($pet->retired_at !== null || $pet->ageMonthsAt($at) >= PetAgeRules::BREEDING_MAXIMUM_MONTHS) {
                    $expiredListingPetIds[] = $pet->id;
                }
                $completedCareId = $this->synchronizePet($owner, $pet, $at, $thresholds);
                if ($completedCareId !== null) {
                    $completedCareIds[] = $completedCareId;
                }
            }

            if ($expiredListingPetIds !== []) {
                BreedingListing::query()->whereIn('pet_id', $expiredListingPetIds)->where('is_active', true)->update(['is_active' => false]);
            }

            return $completedCareIds;
        }, attempts: 3);
    }

    /**
     * Only boarding or an impending death requires settlement. Earlier care can change the projected outcome.
     *
     * @param  array<string, int>  $thresholds
     */
    private function synchronizePet(User $owner, Pet $pet, CarbonImmutable $at, array &$thresholds): ?int
    {
        $transition = null;
        if (($pet->boarding_periods ?? []) === [] && $pet->archivedAt() === null) {
            $transition = $this->calculator->advance($at->getTimestamp(), PetLifecycleSnapshot::fromPet($pet));
            if ($transition->diedAt === null) {
                return null;
            }
        }

        $completedCareId = $this->careCompletion->completeDue($owner, $pet, $at, $thresholds);
        if ($pet->archivedAt() === null) {
            if ($transition === null || $completedCareId !== null) {
                $transition = $this->calculator->advance($at->getTimestamp(), PetLifecycleSnapshot::fromPet($pet));
            }
            $pet->applyLifecycleTransition($transition);
        }
        $this->persist($pet);

        return $completedCareId;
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

        if ($pet->died_at !== null) {
            $this->history->record($pet, 'life.death', 'life.death:'.$pet->id, $pet->died_at, [
                'stage' => 'completed', 'automatic' => false,
                'changes' => [],
            ]);
        } elseif ($pet->surrendered_at !== null) {
            $this->history->record($pet, PetHistoryRules::SURRENDERED, 'ownership:surrender', $pet->surrendered_at);
        }
        if ($retiredAt !== null) {
            $this->history->record($pet, 'life.retirement', 'life.retirement:'.$pet->id.':'.$retiredAt->getTimestamp(), $retiredAt, [
                'stage' => 'completed', 'automatic' => false, 'changes' => [],
            ]);
        }
    }
}
