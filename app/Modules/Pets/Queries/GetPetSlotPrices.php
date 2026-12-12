<?php

namespace App\Modules\Pets\Queries;

final class GetPetSlotPrices
{
    /** @return array<int, array{coins:int, gems:int}> */
    public function handle(): array
    {
        $configured = config('pet_slots.prices', []);
        $prices = [];

        for ($slot = 2; isset($configured[$slot]); $slot++) {
            $price = $configured[$slot];
            if (! is_int($price['coins'] ?? null) || $price['coins'] < 1
                || ! is_int($price['gems'] ?? null) || $price['gems'] < 1) {
                break;
            }

            $prices[$slot] = ['coins' => $price['coins'], 'gems' => $price['gems']];
        }

        return $prices;
    }
}
