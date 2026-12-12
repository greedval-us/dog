<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Modules\Pets\Calculators\PetReservationRules;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetGameEventParticipation;
use App\Modules\Pets\Queries\GetNextPetReservation;
use Carbon\CarbonImmutable;

final class PetEventReservation
{
    public function __construct(
        private GetGameEventParticipation $participation,
        private GetNextPetReservation $reservations,
    ) {}

    /** The caller holds the pet lock so simultaneous registrations cannot exceed its participation limits. */
    public function assertCanRegister(Pet $pet, GameEvent $event): void
    {
        if (($reason = $this->participation->petReason($pet, $event)) !== null) {
            throw new GameEventUnavailable($reason);
        }
    }

    public function assertAvailable(Pet $pet, CarbonImmutable $from, CarbonImmutable $until): void
    {
        $refusal = PetReservationRules::refusal($this->nextStartsAt($pet, $from), $until);
        if ($refusal !== null) {
            throw PetUnavailable::forCare($refusal);
        }
    }

    public function nextStartsAt(Pet $pet, CarbonImmutable $at): ?CarbonImmutable
    {
        return $this->reservations->handle($pet, $at);
    }
}
