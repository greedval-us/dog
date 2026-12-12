<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\Pet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class GetNextPetReservation
{
    public function handle(Pet $pet, CarbonImmutable $at): ?CarbonImmutable
    {
        return GameEvent::query()->whereIn('status', ['registration', 'frozen'])->where('ends_at', '>', $at)
            ->whereHas('entries', fn (Builder $entries) => $entries->involvingPets([$pet->id])->physical()->whereIn('status', ['registered', 'frozen']))
            ->orderBy('closes_at')->first(['closes_at'])?->closes_at;
    }
}
