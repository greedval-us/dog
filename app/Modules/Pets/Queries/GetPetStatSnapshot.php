<?php

namespace App\Modules\Pets\Queries;

use App\Models\Pet;
use App\Modules\Pets\DTO\PetStatSnapshot;

final class GetPetStatSnapshot
{
    public function handle(Pet $pet): PetStatSnapshot
    {
        return PetStatSnapshot::fromPet($pet);
    }
}
