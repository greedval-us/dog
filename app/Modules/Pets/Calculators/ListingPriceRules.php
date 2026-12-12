<?php

namespace App\Modules\Pets\Calculators;

final class ListingPriceRules
{
    public const int MINIMUM = 1;

    public const int MAXIMUM = 1_000_000;

    public const array RANGE = ['min' => self::MINIMUM, 'max' => self::MAXIMUM];

    public static function allows(int $price): bool
    {
        return $price >= self::MINIMUM && $price <= self::MAXIMUM;
    }

    /** @return array{min:int, max:int, default:int} */
    public static function withDefault(int $suggestedPrice): array
    {
        return [...self::RANGE, 'default' => max(self::MINIMUM, min(self::MAXIMUM, $suggestedPrice))];
    }
}
