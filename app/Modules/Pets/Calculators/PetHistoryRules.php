<?php

namespace App\Modules\Pets\Calculators;

final class PetHistoryRules
{
    public const string OWNERSHIP_CHANGED = 'ownership_changed';

    public const string SURRENDERED = 'surrendered';

    public const int DEFAULT_DAYS = 7;

    public const int RETENTION_DAYS = 30;

    public const array PERIODS = [self::DEFAULT_DAYS, self::RETENTION_DAYS];

    public static function period(int $days): int
    {
        return in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_DAYS;
    }
}
