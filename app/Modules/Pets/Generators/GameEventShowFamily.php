<?php

namespace App\Modules\Pets\Generators;

final class GameEventShowFamily
{
    public const SIZE = 4;

    /** @return array{family: string, owner_id: int, breeder_key: string, kennel_key: string, dog_id: int, parent_id: int|null} */
    public static function member(int $sourceShowId, int $slot): array
    {
        $family = 'show-'.$sourceShowId.'-family-'.intdiv($slot, self::SIZE);
        $position = $slot % self::SIZE;
        $firstId = -1 - (int) hexdec(substr(hash('sha256', $family), 0, 12)) * 8;

        return [
            'family' => $family,
            'owner_id' => $firstId - self::SIZE,
            'breeder_key' => $family.'-breeder',
            'kennel_key' => $family.'-kennel',
            'dog_id' => $firstId - $position,
            'parent_id' => $position === 0 ? null : $firstId,
        ];
    }
}
