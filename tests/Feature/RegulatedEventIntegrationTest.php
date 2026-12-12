<?php

use App\Models\Achievement;
use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\PetSportRecord;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Actions\RegisterGameEvent;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Queries\GetGameEvents;
use App\Modules\Pets\Queries\GetPetCareer;
use App\Modules\Pets\Services\Events\GameEventRoster;
use App\Modules\Pets\Services\Events\GameEventSchedule;
use App\Modules\Pets\Services\GameEventAdmission;
use App\Modules\Pets\Services\GameEventProcessor;
use App\Modules\Players\Queries\GetPlayerGameStatistics;
use Database\Seeders\AchievementSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function regulatedIntegrationEvent(string $discipline, array $regulation = [], int $fieldSize = 1): GameEvent
{
    return GameEvent::factory()->create([
        'discipline' => $discipline,
        'rules' => [
            'version' => 3, 'fee' => 25, 'prizes' => [100, 60, 40], 'energy_cost' => 10,
            'stages' => $discipline === 'conformation' ? ['type', 'structure', 'movement'] : ['opening', 'technical', 'finish'],
            'field_size' => $fieldSize, 'time_limit' => 360,
            'regulation' => array_replace([
                'version' => 1, 'system' => 'rkf', 'rank' => 'qualifying', 'country' => 'RU',
                'region' => 'moscow', 'judgeId' => 'judge-1', 'judgeName' => 'Judge One', 'format' => $discipline,
            ], $regulation),
        ],
    ]);
}

function regulatedClearFrozenEntry(GameEvent $event, Pet $pet, array $classification, int $stat = 100): GameEventEntry
{
    $event->update(['status' => 'frozen', 'seed' => 'regulated-clear-fixture']);
    $stages = app(RegulatedEventRules::class)->stages($event->discipline, $event->rules['regulation'], $classification);
    $event->update(['rules' => [...$event->rules, 'stages' => $stages]]);
    $plan = [...$classification, 'stages' => array_fill(0, count($stages), 'careful')];
    $snapshot = app(GameEventAdmission::class)->snapshot($event, $pet, $plan, []);
    $snapshot['stats'] = array_fill_keys(array_keys($snapshot['stats']), $stat);
    $snapshot['states'] = array_fill_keys(array_keys($snapshot['states']), 100);
    $snapshot['exterior'] = ['type' => 100, 'structure' => 100, 'movement' => 100];
    $randomness = new GameEventRandomness;
    $attempt = 0;
    do {
        $token = $randomness->token('clear-entry:'.$event->id.':'.$pet->id.':'.$attempt++);
        $draws = $randomness->draws($event->seed.':entry:'.$token, count($stages) * 2);
        $clear = collect($draws)->every(fn (float $draw, int $index): bool => $draw > ($index % 2 === 0 ? 0.8 : 0.32));
    } while (! $clear);

    return GameEventEntry::factory()->for($event, 'event')->for($pet)->for($pet->user)->create([
        'status' => 'frozen', 'plan' => $plan, 'snapshot' => $snapshot, 'operation_token' => $token,
        'division' => app(GameEventAdmission::class)->division($event, $pet, $plan),
    ]);
}

test('agility freezes discipline experience and effective warm up gear once and settles from that saved preparation', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('agility');
    $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create();
    $record = PetSportRecord::factory()->for($pet)->create(['discipline' => 'agility', 'experience' => 40]);
    PetSportRecord::factory()->for($pet)->create(['discipline' => 'nosework', 'experience' => 500]);
    $gear = InventoryItem::factory()->for($pet->user)->create(['remaining_uses' => 3, 'characteristics' => [
        'competition' => ['slot' => 'preparation', 'disciplines' => ['agility'], 'phase' => 'preparation',
            'sizes' => ['small', 'medium', 'large'], 'modifiers' => ['focus' => 0.05, 'precision' => 0.03],
            'description' => ['ru' => 'Разминка', 'en' => 'Warm-up']],
    ]]);
    $dogs = app(GetGameEvents::class)->registrationDogs($pet->user, 'en', $event);
    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['sport_class' => 'agility_1', 'stages' => array_fill(0, 3, 'balanced')], [$gear->id], 25, (string) Str::uuid());
    $this->travelTo($event->closes_at);
    app(GameEventProcessor::class)->processDue();
    $frozen = $entry->fresh()->snapshot;
    $record->update(['experience' => 900]);
    $gear->refresh()->update(['characteristics' => []]);
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();
    app(GameEventProcessor::class)->processDue();

    expect($dogs[0]['preparation']['careerExperience'] ?? null)->toBe(40.0);
    expect($dogs[0]['preparation']['consistencyBonus'] ?? null)->toBe(0.04);
    expect($frozen['career_experience'])->toBe(40);
    expect($entry->fresh()->result['preparation']['careerExperience'] ?? null)->toBe(40);
    expect($entry->fresh()->result['preparation']['consistencyBonus'] ?? null)->toBe(0.04);
    expect($entry->fresh()->result['preparation']['modifiers']['precision'])->toBe(0.03);
    expect($entry->fresh()->status)->toBe('completed');
    expect($gear->fresh()->remaining_uses)->toBe(2);
    $this->assertDatabaseCount('item_usages', 1);
    expect($entry->fresh()->snapshot)->toBe($frozen);
    expect($pet->user->notifications()->get()->where('data.kind', 'competition_result')->sole()->data['actionUrl'])
        ->toBe(route('game-events.show', $event->id, absolute: false));
});

test('prohibited agility course equipment is rejected without charging or spending an item use', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('agility');
    $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create();
    $gear = InventoryItem::factory()->for($pet->user)->create(['characteristics' => [
        'competition' => ['slot' => 'body', 'disciplines' => ['agility'], 'phase' => 'performance',
            'sizes' => ['small', 'medium', 'large'], 'modifiers' => ['pace' => 0.1],
            'description' => ['ru' => 'Ошейник', 'en' => 'Collar']],
    ]]);

    expect(fn () => app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['sport_class' => 'agility_1', 'stages' => array_fill(0, 3, 'balanced')], [$gear->id], 25, (string) Str::uuid()))
        ->toThrow(GameEventUnavailable::class, 'events.errors.agility_gear');

    expect($pet->user->fresh()->coins)->toBe(500);
    expect($gear->fresh()->remaining_uses)->toBe(5);
    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
    $this->assertDatabaseCount('item_usages', 0);
});

test('nosework entry options and frozen result use the same class deadline after balance changes', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('nosework', ['version' => 2, 'format' => 'odor_test']);
    $event->update(['rules' => [...$event->rules, 'stages' => ['odor_test']]]);
    $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create([
        'energy' => 50, 'energy_max' => 100, 'satiety' => 0, 'hydration' => 0,
        'speed' => 0, 'strength' => 0, 'agility' => 0, 'endurance' => 0, 'obedience' => 0, 'intelligence' => 0,
    ]);
    $record = PetSportRecord::factory()->for($pet)->create(['discipline' => 'nosework', 'experience' => 40]);
    $gear = InventoryItem::factory()->for($pet->user)->create(['characteristics' => [
        'competition' => ['slot' => 'body', 'disciplines' => ['nosework'], 'phase' => 'performance',
            'sizes' => ['small', 'medium', 'large'], 'modifiers' => ['stamina' => 0.05, 'precision' => -0.03],
            'description' => ['ru' => 'Поисковая шлейка', 'en' => 'Search harness']],
    ]]);
    $dogs = app(GetGameEvents::class)->registrationDogs($pet->user, 'en', $event);
    $option = collect($dogs[0]['entryOptions'])->firstWhere('key', 'nw_test:pr1:birch');
    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'birch', 'stages' => ['careful']], [$gear->id], 25, (string) Str::uuid());
    $this->travelTo($event->closes_at);
    app(GameEventProcessor::class)->processDue();
    $frozen = $entry->fresh()->snapshot;
    config(['event_regulations.regulations.nosework.time_limits.nw_test' => 600]);
    $record->update(['experience' => 900]);
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();
    app(GameEventProcessor::class)->processDue();

    expect($option['timeLimitSeconds'] ?? null)->toBe(120);
    expect($frozen['nosework_time_limit'] ?? null)->toBe(120);
    $result = $entry->fresh()->result;
    expect($result['preparation']['careerExperience'])->toBe(40);
    expect($result['preparation']['modifiers']['precision'])->toBe(-0.03);
    expect($result['stages'][0])->toMatchArray(['timeLimit' => 120, 'timedOut' => true, 'qualified' => false, 'score' => 0, 'note' => 'timeout']);
    expect($result['qualified'])->toBeFalse();
    expect($entry->fresh()->rank)->toBeNull();
    expect($entry->fresh()->prize)->toBe(0);
    expect($entry->titles()->where('code', 'NW_ODOR_TEST')->exists())->toBeFalse();
    expect($gear->fresh()->remaining_uses)->toBe(4);
    $this->assertDatabaseCount('item_usages', 1);
});

test('a show freezes its presentation policy and records the actual handling contribution separately from exterior', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('conformation', ['version' => 2]);
    $breed = Dog::factory()->create(['breed' => 'german_shepherd']);
    $pet = Pet::factory()->for($breed)->for(User::factory()->state(['coins' => 500]))->create();
    PetSportRecord::factory()->for($pet)->create(['discipline' => 'conformation', 'experience' => 40]);
    $gear = InventoryItem::factory()->for($pet->user)->create(['characteristics' => [
        'competition' => ['slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'performance',
            'sizes' => ['small', 'medium', 'large'], 'modifiers' => ['pace' => 0.07, 'focus' => -0.04],
            'description' => ['ru' => 'Ринговка', 'en' => 'Show lead']],
    ]]);
    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['exhibition_class' => 'open', 'stages' => array_fill(0, 3, 'balanced')], [$gear->id], 25, (string) Str::uuid());
    $this->travelTo($event->closes_at);
    app(GameEventProcessor::class)->processDue();
    $frozen = $entry->fresh()->snapshot;
    config([
        'event_regulations.simulation.show_presentation' => ['careful' => 0.5, 'balanced' => 0.5, 'bold' => 0.5],
        'event_regulations.simulation.exterior_weight' => 0.7,
        'event_regulations.simulation.presentation_weight' => 0.3,
        'event_regulations.simulation.minimum_error_probability' => 1,
    ]);
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();
    app(GameEventProcessor::class)->processDue();

    expect($frozen['show_presentation_multipliers'] ?? null)->toMatchArray(['careful' => 0.9, 'balanced' => 1, 'bold' => 1.15]);
    $result = $entry->fresh()->result;
    expect($result['preparation']['careerExperience'])->toBe(40);
    expect(array_column(array_column($result['stages'], 'factors'), 'presentationMultiplier'))->toBe([1, 1, 1.07]);
    expect($result['stages'][2]['factors']['exterior'])->toBe($frozen['exterior']['movement']);
    expect($result['stages'][2]['factors']['exteriorContribution'])->toEqualWithDelta($frozen['exterior']['movement'] * 0.8, 0.0001);
    expect($result['stages'][2]['factors']['mistakeChance'])->toBeLessThan(1);
    $details = app(GetGameEvents::class)->showState($pet->user, $event->fresh(), 'en');
    expect($details['event'])->toMatchArray(['exteriorWeight' => 0.8, 'presentationWeight' => 0.2]);
    expect($result['stages'][2]['factors']['presentationContribution'])->toBeLessThanOrEqual(20);
    expect($pet->user->notifications()->get()->where('data.kind', 'show_result')->sole()->data['actionUrl'])
        ->toBe(route('game-events.show', $event->id, absolute: false));
    expect($gear->fresh()->remaining_uses)->toBe(4);
    $this->assertDatabaseCount('item_usages', 1);
});

test('historical shows without saved weights do not advertise the current balance in a replay', function () {
    $event = regulatedIntegrationEvent('conformation', ['version' => 2]);
    $event->update(['status' => 'settled', 'settled_at' => now()]);
    config(['event_regulations.simulation.exterior_weight' => 0.7, 'event_regulations.simulation.presentation_weight' => 0.3]);

    $details = app(GetGameEvents::class)->showState(User::factory()->create(), $event, 'en');

    expect($details['event'])->not->toHaveKeys(['exteriorWeight', 'presentationWeight']);
});

test('a healthy ten year old dog sees real agility options and can enter its measured height category', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('agility');
    $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create([
        'born_at' => $event->starts_at->subDays(120),
        'event_profile' => ['height_cm' => 45, 'registered' => true],
    ]);

    $dogs = app(GetGameEvents::class)->registrationDogs($pet->user, 'en', $event);
    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['stages' => ['balanced', 'balanced', 'balanced'], 'sport_class' => 'agility_1'], [], 25, (string) Str::uuid());

    expect($dogs[0]['entryOptions'])->not->toBeEmpty();
    expect($dogs[0]['profile']['heightCategory'])->toBe('I');
    expect($entry->division)->toContain('agility_1')->toContain('I');
    expect($pet->fresh()->retired_at)->toBeNull();
});

test('regulated sports keep a single category beyond eight humans rather than awarding independent heats', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('agility', fieldSize: 8);
    foreach (range(1, 9) as $number) {
        $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create([
            'event_profile' => ['height_cm' => 40, 'registered' => true],
        ]);
        app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
            ['stages' => ['balanced', 'balanced', 'balanced'], 'sport_class' => 'agility_1'], [], 25, (string) Str::uuid());
    }
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();

    expect($event->entries()->where('is_npc', false)->distinct()->pluck('division'))->toHaveCount(1);
    expect($event->entries()->where('is_npc', false)->where('status', 'completed')->count())->toBe(9);
    expect($event->entries()->where('is_npc', false)->where('status', 'withdrawn')->count())->toBe(0);
});

test('a show assessment below the qualifying grade earns no placement or certificate even without rivals', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('conformation', ['rank' => 'cac_cf']);
    $breed = Dog::factory()->create(['breed' => 'german_shepherd']);
    $pet = Pet::factory()->for($breed)->for(User::factory()->state(['coins' => 500]))->create([
        'exterior' => ['type' => 0, 'structure' => 0, 'movement' => 0],
    ]);
    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id,
        ['stages' => ['careful', 'careful', 'careful'], 'exhibition_class' => 'open'], [], 25, (string) Str::uuid());
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();

    expect($entry->fresh()->rank)->toBeNull();
    expect($entry->fresh()->prize)->toBe(0);
    expect(PetTitle::query()->where('game_event_entry_id', $entry->id)->exists())->toBeFalse();
});

test('a six month old nosework starter needs a passed odor test and receives a four category entry plan', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('nosework');
    $event->update(['rules' => [...$event->rules, 'stages' => ['interior', 'exterior', 'objects', 'transport']]]);
    $pet = Pet::factory()->for(User::factory()->state(['coins' => 500]))->create(['born_at' => $event->starts_at->subDays(6)]);
    $plan = ['stages' => ['careful', 'careful', 'balanced', 'balanced'], 'sport_class' => 'nw_0', 'program' => 'pr1'];

    expect(fn () => app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id, $plan, [], 25, (string) Str::uuid()))
        ->toThrow(GameEventUnavailable::class);
    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
    PetSportRecord::factory()->for($pet)->create([
        'discipline' => 'nosework', 'regulatory_progress' => ['nosework_tests' => ['pr1' => ['birch'], 'pr2' => []]],
    ]);

    $entry = app(RegisterGameEvent::class)->handle($pet->user, $event->id, $pet->id, $plan, [], 25, (string) Str::uuid());

    expect($entry->plan['stages'])->toHaveCount(4);
    expect($entry->plan['program'])->toBe('pr1');
});

test('a previously completed legacy event keeps its old award identity alongside new certificate kinds', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create();
    $event = GameEvent::factory()->create(['status' => 'settled']);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($pet)->for($pet->user)->create(['status' => 'completed', 'rank' => 1]);
    $title = PetTitle::factory()->for($pet)->create([
        'game_event_entry_id' => $entry->id, 'code' => 'agility_daily_winner', 'discipline' => 'agility', 'frequency' => 'daily',
    ]);

    $state = app(GetGameEvents::class)->showState($pet->user, $event, 'en');

    expect($title->fresh()->kind)->toBe('legacy');
    expect($state['entry']['awards'][0]['kind'])->toBe('legacy');
    expect($state['event']['regulation'])->toBeNull();
});

test('new schedules expose regulated ranks and beginner odor tests without changing registered legacy events', function () {
    $this->travelTo('2026-10-20 06:00:00 UTC');
    $legacy = GameEvent::factory()->create([
        'discipline' => 'agility', 'frequency' => 'daily', 'starts_at' => now()->setTime(9, 0),
        'closes_at' => now()->setTime(8, 45), 'ends_at' => now()->setTime(9, 10),
    ]);
    GameEventEntry::factory()->for($legacy, 'event')->create();
    $oldRules = $legacy->rules;
    config([
        'event_regulations.simulation.canicross_fault_seconds' => 30,
        'event_regulations.simulation.exterior_weight' => 0.7,
        'event_regulations.simulation.presentation_weight' => 0.3,
        'event_regulations.simulation.stage_weights.canicross.0' => ['speed' => 1.0],
    ]);

    app(GameEventSchedule::class)->ensureUpcoming();
    $count = GameEvent::query()->count();
    config(['event_regulations.simulation.exterior_weight' => 0.6, 'event_regulations.simulation.presentation_weight' => 0.4]);
    app(GameEventSchedule::class)->ensureUpcoming();

    expect(GameEvent::query()->count())->toBe($count);
    $show = GameEvent::query()->where('discipline', 'conformation')->orderBy('starts_at')->firstOrFail();
    $ring = GameEvent::query()->where('rules->linked_show_id', $show->id)->firstOrFail();
    expect($show->rules['simulation'])->toMatchArray(['exterior_weight' => 0.7, 'presentation_weight' => 0.3])
        ->and($ring->rules['simulation'])->toBe($show->rules['simulation']);
    $race = GameEvent::query()->where('discipline', 'canicross')->orderBy('starts_at')->firstOrFail();
    expect($race->rules['canicross_fault_seconds'])->toBe(30);
    config(['event_regulations.simulation.stage_weights.canicross.0' => ['strength' => 1.0]]);
    $pet = Pet::factory()->create(['speed' => 0, 'strength' => 100]);
    $dogs = app(GetGameEvents::class)->registrationDogs($pet->user, 'en', $race);
    expect($dogs[0]['preparation']['stages'][0]['weights'])->toEqual(['speed' => 1.0])
        ->and($dogs[0]['preparation']['stages'][0]['quality'])->toBe(0.0);

    expect($legacy->fresh()->rules)->toBe([...$oldRules, 'starting_npc_count' => 4]);
    expect($legacy->entries()->where('is_npc', true)->where('status', 'registered')->count())->toBe(3);
    expect(GameEvent::query()->where('rules->version', 3)->exists())->toBeTrue();
    expect(GameEvent::query()->where('discipline', 'nosework')->where('rules->regulation->format', 'odor_test')->exists())->toBeTrue();
    expect(GameEvent::query()->where('rules->regulation->system', 'fci')->where('rules->regulation->country', 'RU')->exists())->toBeFalse();
    expect(GameEvent::query()->where('frequency', 'weekly')->where('discipline', 'agility')->get()->pluck('rules.regulation.judgeId')->unique()->count())->toBeGreaterThan(1);
});

test('starting entrants satisfy the event registry and retain their actual breed', function (string $discipline) {
    $breed = Dog::factory()->create(['breed' => 'german_shepherd']);
    $regulation = ['version' => 2, 'breedId' => $breed->id, 'rank' => 'specialty'];
    if ($discipline === 'conformation') {
        $breed->update(['event_profile' => null]);
    } else {
        $breed->update(['event_profile' => ['recognized_fci' => true, 'recognized_rkf' => false]]);
        $regulation = ['version' => 2, 'system' => 'fci', 'rank' => 'international'];
    }
    $event = regulatedIntegrationEvent($discipline, $regulation, 8);

    DB::transaction(fn () => app(GameEventRoster::class)->initialize(GameEvent::query()->lockForUpdate()->findOrFail($event->id)));

    $entries = $event->entries()->where('status', 'registered')->where('is_npc', true)->get();
    expect($entries)->toHaveCount(4);
    foreach ($entries as $entry) {
        $snapshot = $entry->snapshot;
        expect($snapshot['breed_id'])->toBe($breed->id);
        expect(app(RegulatedEventRules::class)->validPlan($discipline, $event->rules['regulation'],
            $snapshot['profile'], $snapshot['age_months'], $entry->plan))->toBeTrue();
    }
})->with(['specialty with legacy breed defaults' => 'conformation', 'international agility with FCI-only recognition' => 'agility']);

test('three junior certificates under different judges award one cumulative title and survive processor retries', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->for(Dog::factory()->state(['breed' => 'german_shepherd']))->create([
        'born_at' => now()->subDays(12), 'event_profile' => ['pedigree_verified' => true],
    ]);
    foreach (range(1, 3) as $number) {
        $event = regulatedIntegrationEvent('conformation', ['rank' => 'cac_cf', 'judgeId' => 'junior-judge-'.$number]);
        $entry = regulatedClearFrozenEntry($event, $pet, ['exhibition_class' => 'junior']);
        $this->travelTo($event->ends_at);
        app(GameEventProcessor::class)->processDue();
        expect($entry->fresh()->rank)->toBe(1);
        app(GameEventProcessor::class)->processDue();
    }

    expect($pet->titles()->where('code', 'JCAC')->count())->toBe(3);
    expect($pet->titles()->where('code', 'JCH_RUS')->count())->toBe(1);
    expect($pet->titles()->where('code', 'CH_RUS')->exists())->toBeFalse();
    expect($pet->sportRecords()->where('discipline', 'conformation')->value('starts'))->toBe(3);
    expect($pet->titles()->where('code', 'PLACE_1')->first()->details['classKey'])->toBe('junior');
});

test('agility qualification advances through clear agility runs while jumping does not satisfy the level transition', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create();
    foreach (['agility', 'agility', 'jumping', 'agility'] as $index => $format) {
        $event = regulatedIntegrationEvent('agility', ['format' => $format, 'judgeId' => 'agility-judge-'.($index % 2)]);
        regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'agility_1']);
        $this->travelTo($event->ends_at);
        app(GameEventProcessor::class)->processDue();
        $level = $pet->sportRecords()->where('discipline', 'agility')->first()->regulatory_progress['agility_level'];
        expect($level)->toBe($index === 3 ? 2 : 1);
    }
});

test('an odor test records qualification without a placement and unlocks a beginner search', function () {
    $this->freezeSecond();
    $this->seed(AchievementSeeder::class);
    $pet = Pet::factory()->create(['born_at' => now()->subDays(6)]);
    $event = regulatedIntegrationEvent('nosework', ['format' => 'odor_test']);
    $entry = regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'birch']);
    $this->travelTo($event->ends_at);
    app(GameEventProcessor::class)->processDue();
    app(GameEventProcessor::class)->processDue();

    expect($entry->fresh()->rank)->toBeNull();
    expect($entry->fresh()->prize)->toBe(0);
    expect($entry->titles()->pluck('code')->all())->toBe(['NW_ODOR_TEST']);
    expect($pet->sportRecords()->where('discipline', 'nosework')->first()->regulatory_progress['nosework_tests']['pr1'])->toBe(['birch']);
    $career = app(GetPetCareer::class)->handle($pet->user, $pet->id, 'en');
    expect($career['results']['entries'][0]['rank'])->toBeNull();
    expect($career['titles'][0]['kind'])->toBe('qualification');
    $statistics = app(GetPlayerGameStatistics::class)->handle($pet->user);
    expect($statistics->achievementMetrics()['competition_starts'])->toBe(1);
    expect($statistics->eventFeesCoins)->toBe($entry->fee);
    expect($statistics->competitionPodiums)->toBe(0);
    expect($statistics->competitionWins)->toBe(0);
    expect($statistics->eventPrizeCoins)->toBe(0);
    $this->assertDatabaseHas('player_achievements', [
        'user_id' => $pet->user_id, 'achievement_id' => Achievement::query()->where('code', 'first-competition')->valueOrFail('id'),
        'progress' => 1, 'unlocked_at' => $event->ends_at,
    ]);
    $search = regulatedIntegrationEvent('nosework');
    $options = app(GetGameEvents::class)->registrationDogs($pet->user, 'en', $search)[0]['entryOptions'];
    expect(collect($options)->firstWhere('key', 'nw_0:pr1')['eligible'])->toBeTrue();
});

test('nine qualified sports participants receive one complete standing including ninth place', function () {
    $this->freezeSecond();
    $event = regulatedIntegrationEvent('agility');
    foreach (range(1, 9) as $number) {
        $pet = Pet::factory()->create(['event_profile' => ['height_cm' => 40]]);
        regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'agility_1'], 50 + $number * 5);
    }
    $this->travelTo($event->ends_at);
    app(GameEventProcessor::class)->processDue();

    expect($event->entries()->where('rank', 9)->count())->toBe(1);
    expect($event->entries()->where('status', 'completed')->count())->toBe(9);
});

test('repeat cup wins remain distinct credentials for a single cumulative sports championship', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->for(Dog::factory()->state(['breed' => 'german_shepherd']))->create();
    PetSportRecord::factory()->for($pet)->create([
        'discipline' => 'agility', 'regulatory_progress' => ['agility_level' => 3, 'agility_available_levels' => [3]],
    ]);
    foreach (range(1, 2) as $number) {
        $event = regulatedIntegrationEvent('agility', ['rank' => 'cup', 'judgeId' => 'cup-judge-'.$number]);
        regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'agility_3']);
        $this->travelTo($event->ends_at);
        app(GameEventProcessor::class)->processDue();
    }

    expect($pet->titles()->where('code', 'SPORT_CUP_RUS')->count())->toBe(2);
    expect($pet->titles()->where('code', 'SPORT_NATIONAL_CH')->count())->toBe(1);
});

test('an international show completes the agility championship when its assessment is the last missing credential', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->for(Dog::factory()->state(['breed' => 'german_shepherd']))->create([
        'event_profile' => ['pedigree_verified' => true],
    ]);
    foreach ([['DE', now()->subDays(13)], ['FR', now()->subHour()]] as $index => [$country, $at]) {
        $event = GameEvent::factory()->create([
            'status' => 'settled', 'registration_opens_at' => $at->subDay(), 'closes_at' => $at->subMinutes(15),
            'starts_at' => $at, 'ends_at' => $at->addMinutes(10), 'settled_at' => $at->addMinutes(10),
        ]);
        $entry = GameEventEntry::factory()->for($event, 'event')->for($pet)->for($pet->user)->create(['status' => 'completed']);
        PetTitle::factory()->for($pet)->create([
            'game_event_entry_id' => $entry->id, 'code' => 'CACIAG', 'kind' => 'certificate', 'discipline' => 'agility',
            'regulation_version' => '1', 'awarded_at' => $at,
            'details' => ['judgeId' => 'inter-judge-'.$index, 'country' => $country, 'rank' => 'certificate'],
        ]);
    }
    $show = regulatedIntegrationEvent('conformation', ['rank' => 'cacib', 'system' => 'fci', 'country' => 'DE']);
    regulatedClearFrozenEntry($show, $pet, ['exhibition_class' => 'open']);
    $this->travelTo($show->ends_at);

    app(GameEventProcessor::class)->processDue();

    expect($pet->titles()->where('discipline', 'agility')->where('code', 'CIAG')->count())->toBe(1);
});

test('nosework records the podium of each qualified search category separately from the overall class', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create();
    $event = regulatedIntegrationEvent('nosework');
    $entry = regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'nw_0', 'program' => 'pr2']);
    $this->travelTo($event->ends_at);

    app(GameEventProcessor::class)->processDue();

    expect($entry->fresh()->result['standings'])->toHaveCount(5);
    expect($entry->titles()->where('kind', 'placement')->where('code', 'like', 'NW_CATEGORY_%')->count())->toBe(4);
    expect($entry->titles()->where('code', 'PLACE_1')->count())->toBe(1);
});

test('settlement loads qualification histories together and applies each result to its own dog', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create(['born_at' => now()->subDays(6)]);
    $other = Pet::factory()->create(['born_at' => now()->subDays(8)]);
    PetSportRecord::factory()->for($other)->create(['discipline' => 'nosework', 'starts' => 2, 'tier' => 2,
        'regulatory_progress' => ['nosework_tests' => ['pr1' => ['anise'], 'pr2' => []]]]);
    $event = regulatedIntegrationEvent('nosework', ['version' => 2, 'format' => 'odor_test']);
    $entry = regulatedClearFrozenEntry($event, $pet, ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'birch']);
    regulatedClearFrozenEntry($event, $other, ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'lavender']);
    $this->travelTo($event->ends_at);

    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        app(GameEventProcessor::class)->processDue();
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($entry->titles()->pluck('code')->all())->toBe(['NW_ODOR_TEST']);
    $first = $pet->sportRecords()->sole();
    $second = $other->sportRecords()->sole();
    expect($first->starts)->toBe(1);
    expect($first->regulatory_progress['nosework_tests']['pr1'])->toBe(['birch']);
    expect($second->starts)->toBe(3);
    expect($second->tier)->toBe(2);
    expect($second->regulatory_progress['nosework_tests']['pr1'])->toBe(['anise', 'lavender']);
    expect($event->entries()->where('experience_awarded', 20)->count())->toBe(2);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "game_event_entries" where "game_event_entries"."id" in')
        && str_contains($sql, 'for update')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "pet_sport_records"')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "telegram_accounts"')
        && ! str_contains($sql, ' in (')))->toBeEmpty();
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'insert into "pet_sport_records"')
        || str_contains($sql, 'update "pet_sport_records"')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'insert into "pet_titles"')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "pet_titles"')
        && str_contains($sql, '"regulation_version" in')))->toHaveCount(1);
});

test('events ending together update the same career once per start and exclude unowned NPC entries', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create(['born_at' => now()->subDays(6)]);
    $regulation = ['version' => 2, 'format' => 'odor_test'];
    $weekly = regulatedIntegrationEvent('nosework', $regulation);
    $weekly->update(['frequency' => 'weekly']);
    $entry = regulatedClearFrozenEntry($weekly, $pet, ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'birch']);
    $npc = GameEventEntry::factory()->for($weekly, 'event')->create([
        'status' => 'frozen', 'is_npc' => true, 'user_id' => null, 'pet_id' => null, 'fee' => 0,
        'plan' => $entry->plan, 'snapshot' => $entry->snapshot, 'division' => $entry->division,
    ]);
    $daily = regulatedIntegrationEvent('nosework', $regulation);
    regulatedClearFrozenEntry($daily, $pet, ['sport_class' => 'nw_test', 'program' => 'pr1', 'test_type' => 'lavender']);
    $this->travelTo($daily->ends_at);

    $processor = app(GameEventProcessor::class);
    expect($processor->processDue())->toBe(2)
        ->and($processor->processDue())->toBe(0);

    $career = $pet->sportRecords()->sole();
    expect($career->starts)->toBe(2)
        ->and($career->regulatory_progress['nosework_tests']['pr1'])->toEqualCanonicalizing(['birch', 'lavender'])
        ->and($pet->titles()->where('code', 'NW_ODOR_TEST')->count())->toBe(2)
        ->and($npc->fresh()->status)->toBe('completed')
        ->and($npc->fresh()->experience_awarded)->toBeNull()
        ->and($npc->titles()->exists())->toBeFalse();
});
