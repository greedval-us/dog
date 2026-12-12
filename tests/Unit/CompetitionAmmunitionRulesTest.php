<?php

use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\CanicrossKit;

/** @return array<string, mixed> */
function competitionAmmunitionFixture(): array
{
    return ['slot' => 'body', 'disciplines' => ['canicross'], 'phase' => 'performance',
        'sizes' => ['medium', 'large'], 'modifiers' => ['stamina' => 0.09, 'pace' => -0.05],
        'description' => ['ru' => 'Ровный бег', 'en' => 'Steady running']];
}

test('ammunition compatibility includes discipline size and phase', function (string $discipline, string $size, string $phase, bool $supported) {
    expect((new CompetitionAmmunitionRules)->supports(competitionAmmunitionFixture(), $discipline, $size, $phase))->toBe($supported);
})->with([
    'matching outfit' => ['canicross', 'medium', 'performance', true],
    'different discipline' => ['agility', 'medium', 'performance', false],
    'wrong size' => ['canicross', 'small', 'performance', false],
    'wrong phase' => ['canicross', 'medium', 'preparation', false],
]);

test('unsafe or incomplete ammunition metadata cannot be equipped', function (array $changes) {
    expect((new CompetitionAmmunitionRules)->metadata(['competition' => array_replace(competitionAmmunitionFixture(), $changes)]))->toBeNull();
})->with([
    'unknown slot' => [['slot' => 'collar']],
    'invented discipline' => [['disciplines' => ['speed_challenge']]],
    'empty discipline' => [['disciplines' => []]],
    'duplicate discipline' => [['disciplines' => ['canicross', 'canicross']]],
    'invalid size' => [['sizes' => ['tiny']]],
    'unknown metric' => [['modifiers' => ['strength' => 0.05]]],
    'too strong bonus' => [['modifiers' => ['pace' => 0.11]]],
    'too strong penalty' => [['modifiers' => ['pace' => -0.09]]],
    'not a numeric bonus' => [['modifiers' => ['pace' => '0.05']]],
    'nonfinite bonus' => [['modifiers' => ['pace' => NAN]]],
    'excess total modifiers' => [['modifiers' => ['pace' => 0.10, 'focus' => 0.10]]],
    'slightly over budget' => [['modifiers' => ['precision' => 0.10, 'pace' => 0.07, 'stamina' => 0.010001]]],
    'missing description' => [['description' => ['ru' => 'Подготовка']]],
    'blank description' => [['description' => ['ru' => ' ', 'en' => 'Steady running']]],
    'preparation gear on the course' => [['slot' => 'preparation']],
]);

test('an item exactly at the modifier budget is valid in either order', function (array $modifiers) {
    $item = [...competitionAmmunitionFixture(), 'modifiers' => $modifiers];

    expect((new CompetitionAmmunitionRules)->metadata(['competition' => $item]))->toBe($item);
})->with([
    [['precision' => 0.10, 'pace' => 0.07, 'stamina' => 0.01]],
    [['pace' => 0.07, 'stamina' => 0.01, 'precision' => 0.10]],
]);

test('ordinary items provide no competition modifiers', function () {
    expect((new CompetitionAmmunitionRules)->metadata(['mood' => 10]))->toBeNull();
});

test('virtual runners keep stable equipment ids and prefer a standard harness when it fits', function (string $size, int $harnessId) {
    $ids = array_column(CanicrossKit::forSize($size), 'id', 'slot');

    expect($ids['body'])->toBe($harnessId);
    expect($ids['line'])->toBe(-2);
    expect($ids['handler'])->toBe(-3);
})->with([['small', -4], ['medium', -1], ['large', -1]]);
