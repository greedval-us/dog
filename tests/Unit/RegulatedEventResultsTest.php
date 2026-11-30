<?php

use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\NoseworkStandings;
use App\Modules\Pets\Calculators\RegionalSportAwards;
use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Calculators\RegulatedExhibitionAwards;
use App\Modules\Pets\Calculators\RegulatedSportAwards;
use App\Modules\Pets\Calculators\ShowGroupRules;
use App\Modules\Pets\Calculators\SpecialExhibitionAwards;

function regulatedClassResults(): RegulatedEventResults
{
    $config = dirname(__DIR__, 2).'/config';
    $balance = require $config.'/event_regulations.php';
    $shows = new RegulatedExhibitionAwards($balance);
    $sports = new RegulatedSportAwards($balance);

    return new RegulatedEventResults(new RegulatedEventSimulator($balance), new GameEventRandomness, $shows, $sports,
        new RegionalSportAwards($sports, require $config.'/sport_titles.php'),
        new SpecialExhibitionAwards($shows, [...$balance, 'special_exhibitions' => require $config.'/special_exhibitions.php']),
        new ShowGroupRules, new NoseworkStandings);
}

test('frozen classes retain their complete results, division ranks and ordered awards', function (string $case) {
    $inputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';
    $reference = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/regulated-calculation-expected.json'), true, flags: JSON_THROW_ON_ERROR)[$case];

    $calculated = regulatedClassResults()->calculate(...$inputs($case));

    expect($calculated->ranks)->toBe($reference['ranks']);
    expect($calculated->awards)->toBe($reference['awards']);
    // Preserve integral floats in the encoding so losing the old model's JSON cast fails this comparison.
    expect(array_map(static fn (array $result): string => hash('sha256', json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        $calculated->results))->toBe($reference['resultDigests']);
})->with(['agility', 'agility_combined', 'nosework', 'odor_test', 'canicross', 'show_v1', 'show_v2', 'couple_ring']);

test('a nonqualifying nosework entry still places in individual categories with the saved numeric types', function () {
    $inputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';

    $result = regulatedClassResults()->calculate(...$inputs('nosework'))->results[47];

    expect($result['qualified'])->toBeFalse()
        ->and(array_column($result['standings'], 'rank'))->toBe([null, 1, null, null, 4])
        ->and($result['score'])->toBe(185)
        ->and($result['stages'][0]['score'])->toBe(100);
});

test('an NPC ring result round trips award details independently of the ordered award payload', function () {
    $inputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';
    $arguments = $inputs('couple_ring');
    // A frozen JSON snapshot can retain an integral float supplied by an older writer.
    $arguments[3][3]['snapshot']['breed_id'] = 6.0;

    $calculated = regulatedClassResults()->calculate(...$arguments);

    expect($calculated->awards[1]['details']['breed_id'])->toBe(6.0)
        ->and($calculated->results[68]['ring_awards'][0]['details']['breed_id'])->toBe(6);
});
