<?php

namespace App\Modules\Pets\Actions;

use App\Models\BreedingListing;
use App\Models\BreedingLitter;
use App\Models\BreedingPartner;
use App\Models\CurrencyTransaction;
use App\Models\Pet;
use App\Models\Puppy;
use App\Models\User;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\Calculators\GameplayTiming;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Pets\Enums\PuppyStatus;
use App\Modules\Pets\Exceptions\BreedingUnavailable;
use App\Modules\Pets\Generators\PuppyGenerator;
use App\Modules\Pets\Services\BreedingPreparation;
use App\Modules\Pets\Services\PetLifecycle;
use App\Modules\Players\Calculators\PlayerLevelRules;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerWallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @phpstan-import-type Offspring from PuppyGenerator */
final class StartBreeding
{
    public function __construct(
        private PetLifecycle $lifecycle,
        private BreedingPreparation $preparation,
        private PlayerWallet $wallet,
        private RecordQuestEvent $journal,
    ) {}

    public function handle(User $user, int $petId, string $kind, int $partnerId, int $expectedPrice, string $token): BreedingLitter
    {
        $token = strtolower($token);
        if (! Str::isUuid($token) || $petId < 1 || $partnerId < 1 || $expectedPrice < 0 || ! in_array($kind, ['listing', 'partner'], true)) {
            throw new BreedingUnavailable('breeding.errors.invalid');
        }

        $ownerIds = $this->synchronizeOwners($user, $kind, $partnerId);
        $rolls = [];

        return DB::transaction(function () use ($user, $petId, $kind, $partnerId, $expectedPrice, $token, $ownerIds, &$rolls): BreedingLitter {
            $owners = User::query()->whereKey($ownerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $owner = $owners->get($user->id);
            if ($owner === null || $owner->status !== PlayerStatus::Active) {
                throw new BreedingUnavailable('breeding.errors.blocked');
            }

            $existing = $this->replay($owner, $petId, $kind, $partnerId, $expectedPrice, $token);
            if ($existing !== null) {
                return $existing;
            }

            $minimumLevel = config('doglive.breeding_minimum_level');
            if (PlayerLevelRules::progress($owner->experience)['level'] < $minimumLevel) {
                throw new BreedingUnavailable('breeding.errors.level');
            }
            $operationKey = 'breeding:'.$token;
            if (CurrencyTransaction::query()->whereIn('user_id', $ownerIds)->where('operation_key', $operationKey)->exists()) {
                throw new BreedingUnavailable('breeding.errors.token');
            }

            [$own, $other, $offer] = $this->lockParentsAndOffer($owner, $petId, $kind, $partnerId, $expectedPrice);
            $otherOwner = $other->user_id === null ? null : $owners->get($other->user_id);
            $this->assertPartnerAvailable($offer, $own, $other, $otherOwner, $minimumLevel);

            $at = now()->startOfSecond();
            foreach ($owners as $lockedOwner) {
                $this->lifecycle->assertCanAdvance($lockedOwner, $at);
            }
            $prepared = $this->preparation->prepare($own, $other, $offer instanceof BreedingPartner, $at, $rolls);
            $this->payForBreeding($owner, $otherOwner, $offer->price, $operationKey);
            $litter = $this->createLitter($own, $offer, $prepared, $at, $token);
            $this->applyCooldown($own, $offer instanceof BreedingListing ? $other : null, $at);
            $this->journal->record($owner, 'breeding.started');

            return $litter;
        }, attempts: 3);
    }

    /** @return list<int> */
    private function synchronizeOwners(User $user, string $kind, int $partnerId): array
    {
        $ownerIds = [$user->id];
        if ($kind === 'listing') {
            $sellerId = BreedingListing::query()->whereKey($partnerId)->value('user_id');
            if ($sellerId !== null && $sellerId !== $user->id) {
                $ownerIds[] = $sellerId;
            }
        }
        sort($ownerIds);
        foreach (User::query()->whereKey($ownerIds)->orderBy('id')->get() as $owner) {
            $this->lifecycle->synchronizeOwner($owner);
        }

        return $ownerIds;
    }

    private function replay(User $owner, int $petId, string $kind, int $partnerId, int $expectedPrice, string $token): ?BreedingLitter
    {
        $existing = BreedingLitter::query()->where('operation_token', $token)->first();
        if ($existing !== null && ($existing->initiator_id !== $owner->id || $existing->own_pet_id !== $petId
            || $existing->price !== $expectedPrice || ($kind === 'listing' ? $existing->listing_id : $existing->partner_id) !== $partnerId)) {
            throw new BreedingUnavailable('breeding.errors.token');
        }

        return $existing;
    }

    /** @return array{Pet, Pet, BreedingListing|BreedingPartner} */
    private function lockParentsAndOffer(User $owner, int $petId, string $kind, int $partnerId, int $expectedPrice): array
    {
        $query = $kind === 'listing' ? BreedingListing::query() : BreedingPartner::query();
        $candidate = (clone $query)->find($partnerId);
        if ($candidate === null || ! $candidate->is_active || $candidate->price !== $expectedPrice) {
            throw new BreedingUnavailable($candidate !== null && $candidate->price !== $expectedPrice ? 'breeding.errors.price' : 'breeding.errors.unavailable');
        }

        $pets = Pet::query()->whereKey([$petId, $candidate->pet_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $own = $pets->get($petId);
        $other = $pets->get($candidate->pet_id);
        $offer = $query->lockForUpdate()->find($partnerId);
        if ($own === null || $other === null || $own->user_id !== $owner->id || $offer === null || ! $offer->is_active || $offer->pet_id !== $other->id) {
            throw new BreedingUnavailable('breeding.errors.unavailable');
        }
        if ($offer->price !== $expectedPrice) {
            throw new BreedingUnavailable('breeding.errors.price');
        }

        return [$own, $other, $offer];
    }

    private function assertPartnerAvailable(BreedingListing|BreedingPartner $offer, Pet $own, Pet $other, ?User $otherOwner, int $minimumLevel): void
    {
        if ($offer instanceof BreedingPartner) {
            if ($other->user_id !== null) {
                throw new BreedingUnavailable('breeding.errors.unavailable');
            }

            return;
        }

        if ($offer->user_id !== $other->user_id || $otherOwner === null || $otherOwner->status !== PlayerStatus::Active
            || PlayerLevelRules::progress($otherOwner->experience)['level'] < $minimumLevel
            || $own->sex !== PetSex::Female || $other->sex !== PetSex::Male) {
            throw new BreedingUnavailable('breeding.errors.unavailable');
        }
    }

    private function payForBreeding(User $owner, ?User $otherOwner, int $price, string $operationKey): void
    {
        if ($price === 0 || $otherOwner?->id === $owner->id) {
            return;
        }

        try {
            $this->wallet->change($owner, 'coins', -$price, $operationKey, 'breeding_payment');
            if ($otherOwner !== null) {
                $this->wallet->change($otherOwner, 'coins', $price, $operationKey, 'breeding_income');
            }
        } catch (InsufficientFunds) {
            throw new BreedingUnavailable('breeding.errors.funds');
        }
    }

    /** @param array{father:Pet, mother:Pet, snapshots:array<string,mixed>, puppies:list<Offspring>, sirePuppyIndex:int} $prepared */
    private function createLitter(Pet $own, BreedingListing|BreedingPartner $offer, array $prepared, CarbonImmutable $at, string $token): BreedingLitter
    {
        $father = $prepared['father'];
        $mother = $prepared['mother'];
        $bornAt = $at->addSeconds(config('doglive.breeding_birth_seconds', GameplayTiming::BREEDING_BIRTH_SECONDS));
        $expiresAt = $bornAt->addDays(config('doglive.puppy_decision_days'));
        $litter = BreedingLitter::query()->create([
            'operation_token' => $token, 'initiator_id' => $own->user_id, 'own_pet_id' => $own->id,
            'listing_id' => $offer instanceof BreedingListing ? $offer->id : null,
            'partner_id' => $offer instanceof BreedingPartner ? $offer->id : null,
            'father_id' => $father->id, 'mother_id' => $mother->id, 'price' => $offer->price,
            'snapshots' => $prepared['snapshots'],
            'born_at' => $bornAt, 'expires_at' => $expiresAt,
        ]);
        foreach ($prepared['puppies'] as $index => $puppy) {
            $potentials = [];
            foreach ($puppy['potentials'] as $stat => $potential) {
                $potentials[$stat.'_potential'] = $potential;
            }
            Puppy::query()->create([
                'litter_id' => $litter->id, 'dog_id' => $own->dog_id, 'father_id' => $father->id, 'mother_id' => $mother->id,
                'user_id' => $index === $prepared['sirePuppyIndex'] ? $father->user_id : $mother->user_id,
                'status' => PuppyStatus::Unborn, 'name' => '№'.($index + 1), 'sex' => $puppy['sex'], 'coat_color' => $puppy['coat_color'],
                'generation' => max($father->generation, $mother->generation) + 1, 'exterior' => $puppy['exterior'],
                'expires_at' => $expiresAt, ...$potentials,
            ]);
        }

        return $litter;
    }

    private function applyCooldown(Pet $own, ?Pet $listedPartner, CarbonImmutable $at): void
    {
        $own->breeding_available_at = $at->addSeconds(config('doglive.breeding_cooldown_seconds', GameplayTiming::BREEDING_COOLDOWN_SECONDS));
        $own->save();
        if ($listedPartner !== null) {
            $listedPartner->breeding_available_at = $own->breeding_available_at;
            $listedPartner->save();
        }
    }
}
