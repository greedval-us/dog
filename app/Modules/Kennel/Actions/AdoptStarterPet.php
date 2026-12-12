<?php

namespace App\Modules\Kennel\Actions;

use App\Models\Pet;
use App\Models\User;
use App\Modules\Kennel\DTO\AdoptStarterPetData;
use App\Modules\Kennel\Enums\KennelPetAge;
use App\Modules\Kennel\Exceptions\AdoptionUnavailable;
use App\Modules\Kennel\Exceptions\StarterPetAlreadyClaimed;
use App\Modules\Kennel\Services\KennelPetFactory;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\Services\PetLifecycle;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Services\PlayerProgress;
use Illuminate\Support\Facades\DB;

final class AdoptStarterPet
{
    public function __construct(
        private KennelPetFactory $pets,
        private PetLifecycle $lifecycle,
        private PlayerProgress $progress,
        private RecordQuestEvent $journal,
    ) {}

    public function handle(User $user, AdoptStarterPetData $data): Pet
    {
        if (KennelPetAge::tryFrom((string) $data->ageMonths) === null) {
            throw new AdoptionUnavailable('ownership.errors.age');
        }
        $name = $this->pets->normalizedName($data->name);
        $this->lifecycle->synchronizeOwner($user);

        return DB::transaction(function () use ($user, $data, $name): Pet {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($owner->status !== PlayerStatus::Active) {
                throw new AdoptionUnavailable('Your account is blocked.');
            }

            if ($owner->freePetSlots() === 0) {
                throw new AdoptionUnavailable('You need a free dog slot. Unlock a place on the My dog page.');
            }

            $this->lifecycle->assertCanAdvance($owner);

            if (! $owner->canClaimStarterPet()) {
                throw new StarterPetAlreadyClaimed;
            }

            User::query()->whereKey($owner->id)->whereNull('starter_pet_claimed_at')
                ->update(['starter_pet_claimed_at' => now()]);

            $dog = $this->pets->availableBreed($data->dogId);

            $pet = $this->pets->make($dog, $name, $data->ageMonths);
            $pet->user()->associate($user);
            $pet->save();
            $this->progress->refreshAchievements($owner, [AchievementMetric::FirstDog, AchievementMetric::ActiveDogs], notifyOnUnlock: true);
            $this->journal->record($owner, 'dog.acquired');

            return $pet;
        }, attempts: 3);
    }
}
