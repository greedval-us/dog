<?php

namespace App\Modules\Inventory\Calculators;

final class ItemQuality
{
    public const int MINIMUM = 1;

    public const int MAXIMUM = 10;

    public static function clamp(int $quality): int
    {
        return max(self::MINIMUM, min(self::MAXIMUM, $quality));
    }
}
