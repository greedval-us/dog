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

test('scheduled events cite the title rules of the governing body', function (string $discipline, string $system, string $source) {
    $schedule = scheduledEventRules([]);
    $sources = (require dirname(__DIR__, 2).'/config/event_regulations.php')['sources'];
    $rank = $discipline === 'conformation' ? 'cacib' : 'certificate';

    $regulation = $schedule->regulation($discipline, 'daily', new DateTimeImmutable('2026-01-04T20:00:00+03:00'), overrides: ['rank' => $rank, 'system' => $system]);

    expect($regulation['sources'])->toContain(['key' => $source, 'url' => $sources[$source]]);
})->with([
    'international show' => ['conformation', 'fci', 'fci_championships'],
    'international agility' => ['agility', 'fci', 'fci_agility_champion'],
    'national show' => ['conformation', 'rkf', 'rkf_championships'],
    'national agility' => ['agility', 'rkf', 'rkf_sport_titles'],
]);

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
