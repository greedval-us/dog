<?php

use App\Modules\Pets\Calculators\ScheduledEventRules;

/** @param list<int> $breedIds */
function scheduledEventRules(array $breedIds): ScheduledEventRules
{
    $config = dirname(__DIR__, 2).'/config';

    return new ScheduledEventRules(
        (require $config.'/game-events.php')['regulation_calendar'],
        require $config.'/event_regulations.php',
        $breedIds,
    );
}

test('weekly breed competitions cover the entire catalogue once per rotation', function (string $discipline) {
    $breedIds = [2, 5, 7, 11, 15, 16, 21, 23, 27, 29, 31, 36];
    $schedule = scheduledEventRules($breedIds);
    $firstSunday = new DateTimeImmutable('2026-01-04T20:00:00+03:00');

    $weeks = [];
    for ($week = 0; $week < 24; $week++) {
        $weeks[] = $schedule->regulation($discipline, 'weekly', $firstSunday->modify("+{$week} weeks"));
    }

    expect(array_column($weeks, 'breedId'))->toEqualCanonicalizing($breedIds);
    expect(array_column($weeks, 'sportScope'))->toBe(array_merge(...array_fill(0, 12, ['breed', 'general'])));
})->with(['agility', 'nosework', 'canicross']);

test('an empty breed catalogue keeps the weekly competition open to all breeds', function () {
    $schedule = scheduledEventRules([]);

    $rules = $schedule->regulation('agility', 'weekly', new DateTimeImmutable('2026-01-04T20:00:00+03:00'));

    expect($rules['sportScope'])->toBe('general');
    expect($rules)->not->toHaveKey('breedId');
});
