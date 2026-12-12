<?php

namespace App\Modules\Pets\Actions;

use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\PetOwnershipEligibility;
use App\Modules\Pets\Services\PetLifecycleSynchronization;
use App\Modules\Players\Enums\PlayerStatus;
use Illuminate\Support\Facades\DB;

final class SurrenderPet
{
    public function __construct(
        private PetLifecycleSynchronization $lifecycle,
        private PetOwnershipEligibility $eligibility,
        private PetDecayCalculator $decay,
    ) {}

    public function handle(User $user, int $petId): Pet
    {
        $this->lifecycle->synchronizeOwner($user);

        return DB::transaction(function () use ($user, $petId): Pet {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($owner->status !== PlayerStatus::Active) {
                throw new PetUnavailable('Your account is blocked.');
            }
            $pet = $owner->pets()->lockForUpdate()->findOrFail($petId);
            $this->lifecycle->assertCanAdvance($owner);
            if ($pet->surrendered_at !== null) {
                return $pet;
            }
            $at = now();
            $pet->advanceTo($at, $this->decay);
            if (($reason = $this->eligibility->reason($pet)) !== null) {
                throw new PetUnavailable($reason);
            }
            $pet->surrendered_at = $at;
            $pet->is_favorite = false;
            $this->lifecycle->persist($pet);

            return $pet;
        }, attempts: 3);
    }
}
