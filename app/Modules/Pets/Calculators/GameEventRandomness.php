<?php

namespace App\Modules\Pets\Calculators;

final class GameEventRandomness
{
    public function rosterTarget(string $seed, int $fieldSize): int
    {
        $size = max(0, $fieldSize);
        $maximum = intdiv(3 * $size, 5);
        $minimum = min($maximum, intdiv(2 * $size + 4, 5));
        $draw = (int) hexdec(substr(hash('sha256', $seed.':roster-size'), 0, 8));

        return $minimum + $draw % ($maximum - $minimum + 1);
    }

    /** @return list<float> */
    public function draws(string $key, int $count): array
    {
        $draws = [];
        for ($index = 0; $index < $count; $index++) {
            $draws[] = hexdec(substr(hash('sha256', $key.':'.$index), 0, 8)) / 4294967295;
        }

        return $draws;
    }

    public function token(string $key): string
    {
        $hash = hash('sha256', $key);

        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3).'-8'.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }
}
