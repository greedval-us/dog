<?php

namespace App\Modules\Pets\Services;

use App\Models\CurrencyTransaction;
use App\Models\Dog;
use App\Models\Puppy;
use App\Models\PuppyPlacement;
use App\Models\User;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\DTO\NewPetData;
use App\Modules\Pets\Enums\PetStat;
use App\Modules\Pets\Enums\PuppyStatus;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerNotifications;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;

final class PuppyPlacementService
{
    public function __construct(
        private PlayerProgress $progress,
        private PlayerNotifications $notifications,
        private RecordQuestEvent $journal,
        private PlayerWallet $wallet,
    ) {}

    public function replay(User $owner, int $puppyId, string $name, string $token, string $kind, int $price, ?int $sellerId = null): ?PuppyPlacement
    {
        $placement = PuppyPlacement::query()->where('operation_token', $token)->first();
        if ($placement !== null && ($placement->user_id !== $owner->id || $placement->puppy_id !== $puppyId || $placement->name !== $name
            || $placement->kind !== $kind || $placement->price !== $price || $placement->seller_id !== $sellerId)) {
            throw new PetUnavailable('The token was already used for a different puppy placement.');
        }

        return $placement;
    }

    /** The caller holds both players' and puppy locks and commits the payment and placement together. */
    public function place(User $owner, Puppy $puppy, string $name, string $token, string $kind, int $price, ?User $seller = null): PuppyPlacement
    {
        if ($owner->freePetSlots() === 0) {
            throw new PetUnavailable('You need a free dog slot. Unlock a place on the My dog page.');
        }
        if ($kind === 'purchase') {
            $this->payForPuppy($owner, $seller, $price, $token);
        }
        $potentials = [];
        foreach (PetStat::cases() as $stat) {
            $potentials[$stat->potentialColumn()] = $puppy->getAttribute($stat->potentialColumn());
        }
        $dog = Dog::query()->findOrFail($puppy->dog_id);
        $pet = $dog->newPet(new NewPetData(name: $name, sex: $puppy->sex, coatColor: $puppy->coat_color, potentials: $potentials, exterior: $puppy->exterior));
        $pet->forceFill(['father_id' => $puppy->father_id, 'mother_id' => $puppy->mother_id, 'generation' => $puppy->generation,
            'born_at' => $puppy->litter->born_at ?? now()]);
        $pet->user()->associate($owner);
        $pet->save();
        $puppy->forceFill(['status' => PuppyStatus::Placed, 'user_id' => $owner->id, 'pet_id' => $pet->id, 'placed_at' => now(), 'sale_price' => null])->save();
        User::query()->whereKey($owner->id)->whereNull('starter_pet_claimed_at')->update(['starter_pet_claimed_at' => now()]);
        $placement = PuppyPlacement::query()->create([
            'user_id' => $owner->id, 'seller_id' => $seller?->id, 'puppy_id' => $puppy->id, 'pet_id' => $pet->id,
            'operation_token' => $token, 'kind' => $kind, 'price' => $price, 'name' => $name,
        ]);
        $metrics = [AchievementMetric::FirstDog, AchievementMetric::ActiveDogs];
        if ($kind === 'keep') {
            $metrics[] = AchievementMetric::PuppiesKept;
        }
        $this->progress->refreshAchievements($owner, $metrics, notifyOnUnlock: true);
        $this->journal->record($owner, 'dog.acquired');
        $this->journal->record($owner, 'puppy.placed');
        if ($seller !== null && $seller->id !== $owner->id) {
            $this->progress->refreshAchievements($seller, [AchievementMetric::PuppiesSold], notifyOnUnlock: true);
            $this->notifications->petSold($seller, $pet->id, $puppy->name, $price);
        }

        return $placement;
    }

    private function payForPuppy(User $buyer, ?User $seller, int $price, string $token): void
    {
        $operationKey = 'puppy-purchase:'.$token;
        $ownerIds = $seller === null ? [$buyer->id] : [$buyer->id, $seller->id];
        if (CurrencyTransaction::query()->whereIn('user_id', $ownerIds)->whereRaw('LOWER(operation_key) = ?', [$operationKey])->exists()) {
            throw new PetUnavailable('This puppy purchase was already paid for, but its receipt is unavailable. Check your dogs before trying again.');
        }

        try {
            $this->wallet->change($buyer, 'coins', -$price, $operationKey, 'puppy_purchase');
        } catch (InsufficientFunds) {
            throw new PetUnavailable('You do not have enough coins for this puppy.');
        }
        if ($seller !== null) {
            $this->wallet->change($seller, 'coins', $price, $operationKey, 'puppy_sale');
        }
    }
}
