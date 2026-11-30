<?php

use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\NoseworkStandings;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;

function noseworkStandingStage(string $key, int|float $score, int|float $found, int|float $time, bool $qualified = true): array
{
    return ['key' => $key, 'score' => $score, 'found' => $found, 'time' => $time, 'penalties' => 1, 'qualified' => $qualified];
}

function noseworkStandingEntry(?int $rank, array ...$stages): array
{
    return ['rank' => $rank, 'result' => [
        'version' => 3, 'score' => 185, 'time' => 25.5, 'penalties' => 2, 'qualified' => $rank !== null,
        'stages' => $stages, 'preparation' => ['initialFocus' => 85],
    ]];
}

test('nosework categories independently rank qualifying stages by score, finds and time', function () {
    $entries = [
        47 => noseworkStandingEntry(1, noseworkStandingStage('interior', 99, 1, 9), noseworkStandingStage('exterior', 100, 1, 12)),
        11 => noseworkStandingEntry(2, noseworkStandingStage('interior', 100, 1, 12), noseworkStandingStage('exterior', 85, 2, 10)),
        92 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 2, 12), noseworkStandingStage('exterior', 99, 2, 9)),
        19 => noseworkStandingEntry(3, noseworkStandingStage('interior', 100, 2, 12), noseworkStandingStage('exterior', 100, 1, 11)),
        31 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 2, 13), noseworkStandingStage('exterior', 100, 2, 1, false)),
        23 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 3, 1, false), noseworkStandingStage('exterior', 99, 2, 8)),
    ];

    $results = (new NoseworkStandings)->calculate($entries);

    expect(array_map(fn (array $result): array => array_column($result['standings'], 'rank'), $results))->toBe([
        47 => [1, 5, 2], 11 => [2, 4, 5], 92 => [null, 1, 4], 19 => [3, 1, 1], 31 => [null, 3, null], 23 => [null, null, 3],
    ]);
    expect($results[92])->toBe([...$entries[92]['result'], 'standings' => [
        ['key' => 'overall', 'rank' => null, 'score' => 185, 'time' => 25.5, 'penalties' => 2, 'qualified' => false],
        ['key' => 'interior', 'rank' => 1, 'score' => 100, 'time' => 12, 'penalties' => 1, 'qualified' => true],
        ['key' => 'exterior', 'rank' => 4, 'score' => 99, 'time' => 9, 'penalties' => 1, 'qualified' => true],
    ]]);
});

test('nosework standings handle empty classes and categories with no qualifiers', function () {
    $standings = new NoseworkStandings;
    $entries = [
        34 => noseworkStandingEntry(null, noseworkStandingStage('interior', 65, 2, 13, false)),
        85 => noseworkStandingEntry(null, noseworkStandingStage('interior', 70, 1, 10, false)),
    ];

    expect($standings->calculate([]))->toBe([]);
    expect(array_map(fn (array $result): array => array_column($result['standings'], 'rank'), $standings->calculate($entries)))
        ->toBe([34 => [null, null], 85 => [null, null]]);
});

test('nosework stage tiebreaks require strictly equal scores and finds but compare time numerically', function (int|float $score, int|float $found) {
    $entries = [
        10 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 2, 11)),
        20 => noseworkStandingEntry(null, noseworkStandingStage('interior', $score, $found, 9)),
        30 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 2, 10)),
        40 => noseworkStandingEntry(null, noseworkStandingStage('interior', 101, 2, 20)),
        50 => noseworkStandingEntry(null, noseworkStandingStage('interior', 100, 2, 10.0)),
    ];

    $results = (new NoseworkStandings)->calculate($entries);

    expect(array_map(fn (array $result): ?int => $result['standings'][1]['rank'], $results))
        ->toBe([10 => 4, 20 => 2, 30 => 2, 40 => 1, 50 => 2]);
})->with([
    'mixed score types' => [100.0, 2],
    'mixed find types' => [100, 2.0],
]);

test('nosework standings match the pairwise rule for a full simulated v3 class', function (string $class) {
    $simulator = new RegulatedEventSimulator(require dirname(__DIR__, 2).'/config/event_regulations.php');
    $randomness = new GameEventRandomness;
    $snapshot = [
        'version' => 1,
        'stats' => array_fill_keys(['speed', 'strength', 'agility', 'endurance', 'obedience', 'intelligence'], 100),
        'states' => array_fill_keys(['health', 'energy', 'satiety', 'hydration', 'cleanliness', 'bond', 'mood'], 100),
        'skills' => [],
        'modifiers' => [],
    ];
    $rules = ['version' => 3, 'regulation' => ['format' => 'nosework'], 'stages' => ['interior', 'exterior', 'objects', 'transport']];
    $plan = ['sport_class' => $class, 'program' => 'pr1', 'stages' => array_fill(0, 4, 'balanced')];
    $entries = [];
    for ($id = 1; $id <= 24; $id++) {
        $draws = $id <= 2 ? array_fill(0, 8, 0.99) : $randomness->draws('standings:'.$id, 8);
        $result = $simulator->simulate('nosework', $snapshot, $plan, $rules, $draws);
        // Settlement reads the array cast, which round trips the simulator output through JSON.
        $entries[$id] = ['rank' => null, 'result' => json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)];
    }

    $results = (new NoseworkStandings)->calculate($entries);

    foreach ($entries as $id => $entry) {
        foreach ($entry['result']['stages'] as $index => $stage) {
            $ahead = 0;
            foreach ($entries as $candidate) {
                $other = $candidate['result']['stages'][$index];
                if ($other['qualified'] && ($other['score'] > $stage['score']
                    || ($other['score'] === $stage['score'] && $other['found'] > $stage['found'])
                    || ($other['score'] === $stage['score'] && $other['found'] === $stage['found'] && $other['time'] < $stage['time']))) {
                    $ahead++;
                }
            }
            expect($results[$id]['standings'][$index + 1]['rank'])->toBe($stage['qualified'] ? $ahead + 1 : null);
        }
    }
    expect(array_column($results[1]['standings'], 'rank'))->toBe([null, 1, 1, 1, 1]);
    expect($results[2]['standings'])->toBe($results[1]['standings']);
})->with(['nw_0', 'nw_3']);
