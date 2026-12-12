<?php

namespace App\Modules\Pets\Queries;

use App\Models\BreedingLitter;
use App\Models\GameEventEntry;
use App\Models\Pet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

final class PetOwnershipEligibility
{
    /** @param Builder<Pet> $pets */
    public function restrictToTransferable(Builder $pets): void
    {
        $pets->availableForActivity()
            ->whereNotExists($this->reservations()->involvingOuterPet())
            ->whereNotExists($this->pendingLitters(new Expression('pets.id')));
    }

    public function reason(Pet $pet): ?string
    {
        if (! $pet->isActive()) {
            return 'ownership.errors.inactive';
        }
        if ($pet->isBusy()) {
            return 'ownership.errors.busy';
        }
        if ($this->reservations()->involvingPets([$pet->id])->exists()) {
            return 'ownership.errors.event';
        }
        if ($this->pendingLitters($pet->id)->exists()) {
            return 'ownership.errors.litter';
        }

        return null;
    }

    /** @return Builder<GameEventEntry> */
    private function reservations(): Builder
    {
        return GameEventEntry::query()->whereIn('status', ['registered', 'frozen']);
    }

    /**
     * @param  int|Expression<covariant literal-string>  $petId
     * @return Builder<BreedingLitter>
     */
    private function pendingLitters(int|Expression $petId): Builder
    {
        return BreedingLitter::query()->whereNull('delivered_at')->where(function (Builder $query) use ($petId): void {
            $query->where('father_id', $petId)->orWhere('mother_id', $petId);
        });
    }
}
