<?php

namespace App\Modules\Pets\Generators;

final class EventEntrantNames
{
    private const DOGS = [
        'Alba', 'Atlas', 'Bailey', 'Basil', 'Cedar', 'Cleo', 'Cody', 'Dante',
        'Echo', 'Finn', 'Flint', 'Freya', 'Indie', 'Jasper', 'Juno', 'Koda',
        'Leo', 'Lumi', 'Mika', 'Milo', 'Misty', 'Nora', 'Nova', 'Onyx',
        'Pax', 'Piper', 'Remy', 'Rio', 'Robin', 'Rory', 'Skye', 'Tess',
    ];

    private const PREFIXES = ['Alpine', 'Birch', 'Cedar', 'Copper', 'Fern', 'Hazel', 'Maple', 'Meadow', 'Moss', 'River', 'Silver', 'Willow'];

    private const SUFFIXES = ['Brook', 'Cove', 'Dawn', 'Field', 'Glen', 'Hill', 'Lane', 'Leaf', 'Park', 'Peak', 'Ridge', 'Vale'];

    /** @return array{name: string, owner_name: string} */
    public static function fromSeed(string $seed, int $index): array
    {
        $digest = hash('sha256', $seed.':entrants', binary: true);
        $dog = (ord($digest[0]) + 7 * $index) % count(self::DOGS);
        $handle = (ord($digest[1]) * 256 + ord($digest[2]) + 37 * $index)
            % (count(self::PREFIXES) * count(self::SUFFIXES));

        return [
            'name' => self::DOGS[$dog],
            'owner_name' => self::PREFIXES[intdiv($handle, count(self::SUFFIXES))].self::SUFFIXES[$handle % count(self::SUFFIXES)],
        ];
    }
}
