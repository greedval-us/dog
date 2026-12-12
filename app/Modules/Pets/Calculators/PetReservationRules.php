<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\Enums\CareRefusal;
use DateTimeInterface;

final class PetReservationRules
{
    public static function refusal(?DateTimeInterface $reservedAt, DateTimeInterface $until): ?CareRefusal
    {
        return $reservedAt !== null && $reservedAt <= $until ? CareRefusal::EventReserved : null;
    }
}
