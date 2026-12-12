<?php

namespace App\Modules\Pets\Services;

use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\User;
use App\Modules\Pets\Calculators\PetBoardingRules;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Enums\PetBoardingPlan;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Services\PlayerWallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Internal operation; the caller owns the transaction and locks owner, pets, then care receipts.
 *
 * @phpstan-import-type BoardingPeriod from PetBoardingRules
 */
final class PetBoarding
{
    public function __construct(
        private PetBoardingRules $rules,
        private PetDecayCalculator $decay,
        private PetCareCompletion $careCompletion,
        private PlayerWallet $wallet,
    ) {}

    /**
     * @param  Collection<int, Pet>  $pets  All the owner's non-archived dogs, locked by ID.
     * @param  array<string, int>  $thresholds  Random care draws retained across transaction retries.
     * @return list<int> Completed care receipt IDs.
     */
    public function cover(User $owner, Collection $pets, CarbonImmutable $at, array &$thresholds): array
    {
        if ($owner->status !== PlayerStatus::Active) {
            return [];
        }
        $windows = $owner->boarding_absences ?? [];
        if ($owner->boarding_plan !== PetBoardingPlan::Off && $owner->boarding_enabled_at !== null) {
            $idleAt = $owner->boarding_enabled_at->max($owner->last_seen_at ?? $owner->boarding_enabled_at)
                ->addSeconds($this->rules->inactivitySeconds());
            if ($idleAt->lessThanOrEqualTo($at)) {
                $windows[] = [
                    ...$this->rules->period($owner->boarding_plan, $idleAt->getTimestamp(), $at->getTimestamp() + 1),
                    'hourly_price' => $this->rules->hourlyPrice($owner->boarding_plan),
                ];
            }
        }
        if ($windows === []) {
            return [];
        }

        $completed = [];
        $pets = $pets->keyBy('id');
        $pending = null;
        foreach ($windows as $window) {
            $through = min($at->getTimestamp(), $window['ends_at'] - 1);
            if ($window['starts_at'] > $through) {
                continue;
            }
            $pending ??= $this->lockPendingCare($owner, $pets, $at);
            foreach ($pending as $boundary => $receipts) {
                if ($boundary > $through) {
                    break;
                }
                if ($boundary > $window['starts_at']) {
                    $this->purchaseHours($owner, $pets, $window, $boundary - 1);
                }
                foreach ($receipts as $care) {
                    $pet = $pets->get($care->pet_id);
                    if ($pet instanceof Pet && $this->careCompletion->complete($owner, $pet, $care, $care->ends_at, $thresholds)) {
                        $completed[] = $care->id;
                    }
                }
                unset($pending[$boundary]);
            }
            $this->purchaseHours($owner, $pets, $window, $through);
        }
        if ($owner->boarding_absences !== null) {
            $remaining = array_values(array_filter($owner->boarding_absences,
                fn (array $window): bool => $window['ends_at'] > $at->getTimestamp()));
            $owner->boarding_absences = $remaining === [] ? null : $remaining;
            if ($owner->isDirty('boarding_absences')) {
                $owner->save();
            }
        }

        return $completed;
    }

    /**
     * Lock in pet ID order, then settle in finish order across all absence windows.
     *
     * @param  Collection<int, Pet>  $pets
     * @return array<int, list<PetCareAction>>
     */
    private function lockPendingCare(User $owner, Collection $pets, CarbonImmutable $at): array
    {
        $busy = $pets->filter(fn (Pet $pet): bool => $pet->isActive() && $pet->activity_token !== null);
        if ($busy->isEmpty()) {
            return [];
        }

        $receipts = PetCareAction::query()->where('user_id', $owner->id)
            ->whereNull('completed_at')->whereNull('cancelled_at')->where('ends_at', '<=', $at)
            ->where(function (Builder $query) use ($busy): void {
                foreach ($busy as $pet) {
                    $query->orWhere(fn (Builder $pair) => $pair->where('pet_id', $pet->id)
                        ->where('activity_token', $pet->activity_token));
                }
            })
            ->orderBy('pet_id')->orderBy('id')->lockForUpdate()->get();

        $pending = [];
        foreach ($receipts->unique('pet_id') as $care) {
            $pending[$care->ends_at->getTimestamp()][] = $care;
        }
        ksort($pending);

        return $pending;
    }

    /**
     * @param  Collection<int, Pet>  $pets
     * @param  BoardingPeriod  $window
     */
    private function purchaseHours(User $owner, Collection $pets, array $window, int $through): void
    {
        $candidates = [];
        foreach ($pets as $pet) {
            if (! $pet->isActive()) {
                continue;
            }
            $startsAt = $this->nextStart($pet, $window['starts_at']);
            $petThrough = min($through, $pet->naturalDeathAt()->getTimestamp() - 1);
            if ($startsAt > $petThrough) {
                continue;
            }
            $snapshot = clone $pet;
            $snapshot->advanceTo(CarbonImmutable::createFromTimestampUTC($startsAt), $this->decay);
            if (! $snapshot->isActive()) {
                continue;
            }
            $candidates[$pet->id] = ['starts_at' => $startsAt, 'through' => $petThrough];
        }
        $price = $window['hourly_price'] ?? $this->rules->hourlyPrice(PetBoardingPlan::from($window['plan']));
        $allocation = $this->rules->allocate($candidates, $owner->coins, $price);
        foreach ($allocation as $petId => $hours) {
            if ($hours < 1) {
                continue;
            }
            $pet = $pets->get($petId);
            if (! $pet instanceof Pet) {
                continue;
            }
            $startsAt = $candidates[$petId]['starts_at'];
            $endsAt = min($startsAt + $hours * PetBoardingRules::SECONDS_PER_HOUR, $pet->naturalDeathAt()->getTimestamp());
            $payment = $this->wallet->change($owner, 'coins', -$hours * $price,
                'pet-boarding:'.$petId.':'.$startsAt.':'.$hours.':'.$window['plan'], 'pet_boarding');
            $owner->coins = $payment->balance_after;
            $owner->syncOriginalAttribute('coins');
            $pet->boarding_periods = [...($pet->boarding_periods ?? []), [...$window, 'starts_at' => $startsAt, 'ends_at' => $endsAt]];
            $pet->save();
        }
    }

    private function nextStart(Pet $pet, int $idleAt): int
    {
        $startsAt = max($idleAt, $pet->state_updated_at->getTimestamp(), $pet->stats_updated_at->getTimestamp());
        foreach ($pet->boarding_periods ?? [] as $period) {
            $startsAt = max($startsAt, $period['ends_at']);
        }

        return $startsAt;
    }
}
