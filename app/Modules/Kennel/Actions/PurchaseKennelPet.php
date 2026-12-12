<?php

namespace App\Modules\Kennel\Actions;

use App\Models\CurrencyTransaction;
use App\Models\KennelPurchase;
use App\Models\User;
use App\Modules\Kennel\DTO\PurchaseKennelPetData;
use App\Modules\Kennel\Enums\KennelPetAge;
use App\Modules\Kennel\Exceptions\AdoptionUnavailable;
use App\Modules\Kennel\Services\KennelPetFactory;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\Services\PetLifecycle;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PurchaseKennelPet
{
    public function __construct(
        private KennelPetFactory $pets,
        private PlayerWallet $wallet,
        private PetLifecycle $lifecycle,
        private PlayerProgress $progress,
        private RecordQuestEvent $journal,
    ) {}

    public function handle(User $user, PurchaseKennelPetData $data): KennelPurchase
    {
        $token = strtolower($data->token);
        $name = $this->pets->normalizedName($data->name);

        if (! Str::isUuid($token) || $data->dogId < 1 || $data->expectedPrice < 1 || KennelPetAge::tryFrom((string) $data->ageMonths) === null) {
            throw new AdoptionUnavailable('Invalid dog purchase.');
        }
        $this->lifecycle->synchronizeOwner($user);

        return DB::transaction(function () use ($user, $data, $token, $name): KennelPurchase {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($owner->status !== PlayerStatus::Active) {
                throw new AdoptionUnavailable('Your account is blocked.');
            }

            $operationKey = 'kennel:'.$token;
            $existing = $this->previousPurchase($owner, $data, $name, $token, $operationKey);
            if ($existing !== null) {
                return $existing;
            }

            $price = $this->confirmedPrice($owner, $data->expectedPrice);
            $dog = $this->pets->availableBreed($data->dogId);

            $this->lifecycle->assertCanAdvance($owner);

            try {
                $entry = $this->wallet->change($owner, 'coins', -$price, $operationKey, 'kennel_purchase');
            } catch (InsufficientFunds) {
                throw new AdoptionUnavailable('You do not have enough coins for this dog.');
            }

            $pet = $this->pets->make($dog, $name, $data->ageMonths);
            $pet->user()->associate($owner);
            $pet->save();

            User::query()->whereKey($owner->id)->whereNull('starter_pet_claimed_at')
                ->update(['starter_pet_claimed_at' => now()]);

            $purchase = KennelPurchase::query()->create([
                'user_id' => $owner->id,
                'dog_id' => $dog->id,
                'pet_id' => $pet->id,
                'pet_name' => $name,
                'token' => $token,
                'price_paid' => $price,
                'age_months' => $data->ageMonths,
                'currency_transaction_id' => $entry->id,
            ]);
            $this->progress->refreshAchievements($owner, [
                AchievementMetric::FirstDog, AchievementMetric::ActiveDogs, AchievementMetric::KennelPurchases,
            ], notifyOnUnlock: true);
            $this->journal->record($owner, 'dog.acquired');

            return $purchase;
        }, attempts: 3);
    }

    private function previousPurchase(User $owner, PurchaseKennelPetData $data, string $name, string $token, string $operationKey): ?KennelPurchase
    {
        $existing = KennelPurchase::query()->where('user_id', $owner->id)->where('token', $token)->first();
        if ($existing !== null) {
            if ($existing->dog_id !== $data->dogId || $existing->pet_name !== $name || $existing->price_paid !== $data->expectedPrice
                || ($existing->age_months !== 0 && $existing->age_months !== $data->ageMonths)) {
                throw new AdoptionUnavailable('The token was already used for a different dog purchase.');
            }

            return $existing;
        }

        if (CurrencyTransaction::query()->whereBelongsTo($owner)->whereRaw('LOWER(operation_key) = ?', [$operationKey])->exists()) {
            throw new AdoptionUnavailable('This purchase was already paid for, but its receipt is unavailable. Check your dogs before making a new purchase.');
        }

        return null;
    }

    private function confirmedPrice(User $owner, int $expectedPrice): int
    {
        if ($owner->canClaimStarterPet()) {
            throw new AdoptionUnavailable('A free dog is available. Refresh the kennel to claim it.');
        }

        if ($owner->freePetSlots() === 0) {
            throw new AdoptionUnavailable('You need a free dog slot. Unlock a place on the My dog page.');
        }

        $price = config('doglive.kennel_price');
        if (! is_int($price) || $price < 1 || $price !== $expectedPrice) {
            throw new AdoptionUnavailable('The price has changed. Refresh the page before purchasing.');
        }

        return $price;
    }
}
