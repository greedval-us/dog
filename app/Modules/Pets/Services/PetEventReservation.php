<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Modules\Pets\Enums\CareRefusal;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetGameEventParticipation;
use Carbon\CarbonImmutable;

final class PetEventReservation
{
    public function __construct(private GetGameEventParticipation $participation) {}

    /** The caller holds the pet lock so simultaneous registrations cannot exceed its participation limits. */
    public function assertCanRegister(Pet $pet, GameEvent $event): void
    {
        if (($reason = $this->participation->petReason($pet, $event)) !== null) {
            throw new GameEventUnavailable($reason);
        }
    }

    public function assertAvailable(Pet $pet, CarbonImmutable $from, CarbonImmutable $until): void
    {
        if (($reason = $this->reason($this->nextStartsAt($pet, $from), $until)) !== null) {
            throw new PetUnavailable($reason, CareRefusal::EventReserved);
        }
    }

    /** Reuse one reservation lookup when previewing multiple activity durations. */
    public function reason(?CarbonImmutable $reservedAt, CarbonImmutable $until): ?string
    {
        return $reservedAt !== null && $reservedAt->lessThanOrEqualTo($until) ? 'events.errors.reserved' : null;
    }

    public function nextStartsAt(Pet $pet, CarbonImmutable $at): ?CarbonImmutable
    {
        return GameEvent::query()->whereIn('status', ['registration', 'frozen'])->where('ends_at', '>', $at)
            ->whereHas('entries', fn ($query) => $query->involvingPets([$pet->id])->physical()->whereIn('status', ['registered', 'frozen']))
            ->orderBy('closes_at')->first(['closes_at'])?->closes_at;
    }
}
