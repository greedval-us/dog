<?php

namespace App\Modules\Pets\Queries;

use App\Models\User;

final class GetPetSlots
{
    public function __construct(private GetPetSlotPrices $prices) {}

    /** @return list<array{number: int, unlocked: bool, purchasable: bool, coins: int, gems: int, pet: array{id: int, name: string}|null}> */
    public function handle(User $user): array
    {
        $unlocked = (int) User::query()->whereKey($user->id)->value('pet_slots');
        $pets = $user->pets()->active()->oldest('id')->get(['id', 'name']);
        $prices = $this->prices->handle();
        $capacity = max(count($prices) + 1, $unlocked, $pets->count());
        $slots = [];

        for ($number = 1; $number <= $capacity; $number++) {
            $pet = $pets->get($number - 1);
            $slots[] = [
                'number' => $number,
                'unlocked' => $number <= $unlocked || $pet !== null,
                'purchasable' => $pet === null && isset($prices[$number]) && $number === $unlocked + 1,
                'coins' => $prices[$number]['coins'] ?? 0,
                'gems' => $prices[$number]['gems'] ?? 0,
                'pet' => $pet === null ? null : ['id' => $pet->id, 'name' => $pet->name],
            ];
        }

        return $slots;
    }
}
