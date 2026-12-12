<?php

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetDisease;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Actions\RegisterGameEvent;
use App\Modules\Pets\Calculators\GameEventSimulator;
use App\Modules\Pets\Enums\PetActivity;
use App\Modules\Pets\Exceptions\GameEventUnavailable;
use App\Modules\Pets\Queries\GetGameEvents;
use App\Modules\Pets\Services\Events\GameEventSchedule;
use App\Modules\Pets\Services\GameEventAdmission;
use App\Modules\Pets\Services\GameEventProcessor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->freezeSecond();
});

test('preparation explains current care and inherited training potential using the performance calculation', function () {
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create([
        'speed' => 70, 'agility' => 70, 'speed_potential' => 140, 'agility_potential' => 140,
        'health' => 100, 'health_max' => 100, 'energy' => 100, 'energy_max' => 100,
        'hydration' => 50, 'hydration_max' => 100, 'satiety' => 100, 'satiety_max' => 100,
    ]);
    Pet::factory()->create();
    $event = GameEvent::factory()->create();

    $this->actingAs($owner)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->has('dogs', 1)
            ->where('dogs.0.id', $pet->id)
            ->where('dogs.0.preparation.careMultiplier', 0.972)
            ->where('dogs.0.preparation.initialFatigue', 6)
            ->where('dogs.0.preparation.stats.speed', 70)
            ->where('dogs.0.preparation.potentials.speed', 140)
            ->where('dogs.0.preparation.normalizedStats.speed', 50)
            ->where('dogs.0.preparation.stages.0.weights', ['speed' => 0.6, 'agility' => 0.4])
            ->where('dogs.0.preparation.stages.0.quality', 48.6)
            ->where('dogs.0.preparation.blockingReasons', [])
            ->missing('event.seed'));

    $plan = ['stages' => ['balanced', 'balanced', 'balanced']];
    $snapshot = app(GameEventAdmission::class)->snapshot($event, $pet->fresh(), $plan, []);
    $result = app(GameEventSimulator::class)->simulate('agility', $snapshot, $plan, $event->rules, array_fill(0, 6, 0.9));

    expect($result['stages'][0]['factors']['quality'])->toBe(48.6);
    expect($result['preparation']['careMultiplier'])->toBe(0.972);
});

test('registration lists compact title labels without the underlying award documents', function () {
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    $past = GameEvent::factory()->create([
        'status' => 'settled', 'closes_at' => now()->subMinutes(25), 'starts_at' => now()->subMinutes(10), 'ends_at' => now(),
    ]);
    $entry = GameEventEntry::factory()->for($past, 'event')->for($pet)->for($owner)->create(['status' => 'completed', 'completed_at' => now()]);
    PetTitle::factory()->for($entry, 'entry')->for($pet)->create(['details' => ['credential_title_ids' => [10, 20]]]);
    $event = GameEvent::factory()->create();

    $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en', $event);

    expect($dogs[0]['titles'])->toBe([[
        'name' => 'Club winner: Agility', 'discipline' => 'agility', 'frequency' => 'daily', 'awardedAt' => now()->toIso8601String(),
    ]]);
});

test('preparation exposes health energy and conflicting activity before a player pays', function () {
    $owner = User::factory()->create(['coins' => 500]);
    $event = GameEvent::factory()->create();
    $pet = Pet::factory()->for($owner)->create([
        'health' => 50, 'health_max' => 100, 'energy' => 10, 'energy_max' => 100,
        'activity' => PetActivity::Sleep, 'activity_started_at' => now(), 'activity_ends_at' => $event->ends_at,
    ]);
    app(GameEventSchedule::class)->ensureRoster($event);

    $this->actingAs($owner)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->where('dogs.0.preparation.blockingReasons', [
            __('events.errors.health'), __('events.errors.energy'), __('events.errors.busy'),
        ]));
    $initialRoster = $event->entries()->orderBy('id')->pluck('id')->all();
    expect($initialRoster)->toHaveCount(4);

    expect(fn () => app(RegisterGameEvent::class)->handle($owner, $event->id, $pet->id,
        ['stages' => ['balanced', 'balanced', 'balanced']], [], 25, (string) Str::uuid()))
        ->toThrow(GameEventUnavailable::class, 'events.errors.health');

    expect($event->entries()->orderBy('id')->pluck('id')->all())->toBe($initialRoster);
    $this->assertDatabaseMissing('game_event_entries', ['game_event_id' => $event->id, 'user_id' => $owner->id]);
    $this->assertDatabaseCount('currency_transactions', 0);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 500]);
});

test('preparation and direct registration reject a dog voluntarily retired by its owner', function () {
    $owner = User::factory()->create(['coins' => 500]);
    $event = GameEvent::factory()->create();
    $pet = Pet::factory()->for($owner)->create([
        'born_at' => $event->starts_at->subDays(30), 'retired_at' => now(), 'health' => 100, 'health_max' => 100,
        'energy' => 100, 'energy_max' => 100,
    ]);

    $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en', $event);

    expect($dogs[0]['preparation']['blockingReasons'])->toBe([__('events.errors.archived', [], 'en')]);
    expect(fn () => app(RegisterGameEvent::class)->handle($owner, $event->id, $pet->id,
        ['stages' => ['balanced', 'balanced', 'balanced']], [], 25, (string) Str::uuid()))
        ->toThrow(GameEventUnavailable::class, 'events.errors.archived');
    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 500]);
});

test('direct registration checks a disease acquired after an eligible preparation preview', function () {
    $owner = User::factory()->create(['coins' => 500]);
    $event = GameEvent::factory()->create();
    $pet = Pet::factory()->for($owner)->create(['health' => 100, 'energy' => 100]);
    $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en', $event);
    expect($dogs[0]['preparation']['blockingReasons'])->toBe([]);
    PetDisease::factory()->for($pet)->create();

    expect(fn () => app(RegisterGameEvent::class)->handle($owner, $event->id, $pet->id,
        ['stages' => ['balanced', 'balanced', 'balanced']], [], 25, (string) Str::uuid()))
        ->toThrow(GameEventUnavailable::class, 'events.errors.health');

    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 500]);
});

test('an activity ending before registration closes is not presented as a conflict', function () {
    $owner = User::factory()->create();
    $event = GameEvent::factory()->create();
    Pet::factory()->for($owner)->create([
        'health' => 100, 'energy' => 100,
        'activity' => PetActivity::Sleep, 'activity_started_at' => now(), 'activity_ends_at' => $event->closes_at->subMinute(),
    ]);

    $this->actingAs($owner)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->where('dogs.0.isBusy', true)->where('dogs.0.preparation.blockingReasons', []));
});

test('documentary progeny judging does not tell the player to restore the parent for admission', function () {
    $owner = User::factory()->create();
    $parent = Pet::factory()->for($owner)->create(['health' => 40, 'energy' => 0, 'hydration' => 0, 'satiety' => 0]);
    $offspring = Pet::factory()->for($parent->dog)->create(['father_id' => $parent->id]);
    $event = GameEvent::factory()->create(['discipline' => 'progeny']);

    $this->actingAs($owner)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->where('dogs.0.preparation.blockingReasons', [])
            ->where('dogs.0.preparation.careMultiplier', 1)->where('dogs.0.preparation.initialFatigue', 0)
            ->has('dogs.0.offspring', 1)->where('dogs.0.offspring.0.id', $offspring->id));
});

test('registration exposes only the required equipment slots and total group size for its discipline', function (string $discipline, array $slots, ?array $limits) {
    $owner = User::factory()->create();
    $event = GameEvent::factory()->create(['discipline' => $discipline]);

    $details = app(GetGameEvents::class)->showState($owner, $event, 'en')['event'];

    expect($details['requiredGearSlots'])->toBe($slots);
    expect($details['memberLimits'])->toBe($limits);
    expect($details['modifierCap'])->toBe(0.2);
    expect($details['maxConsistencyBonus'])->toBe(0.08);
})->with([
    'canicross' => ['canicross', ['body', 'line', 'handler'], null],
    'couple' => ['couple', [], ['min' => 2, 'max' => 2]],
    'breeders' => ['breeders', [], ['min' => 3, 'max' => 5]],
]);

test('documentary and group registration skip inventory queries', function (string $discipline) {
    $owner = User::factory()->create();
    $event = GameEvent::factory()->make(['discipline' => $discipline, 'rules' => [
        'version' => 3, 'regulation' => ['format' => $discipline === 'progeny' ? 'documentary' : $discipline.'_ring'],
    ]]);
    $queries = app(GetGameEvents::class);
    $this->expectsDatabaseQueryCount(0);

    expect($queries->registrationEquipment($owner, 'en', $event))->toBeEmpty();
})->with(['progeny', 'couple', 'breeders']);

test('a single narrow offspring query includes a child for both parents and preserves the title count', function () {
    $owner = User::factory()->create();
    $father = Pet::factory()->for($owner)->create();
    $mother = Pet::factory()->for($owner)->for($father->dog)->create();
    $child = Pet::factory()->for($father->dog)->create(['father_id' => $father->id, 'mother_id' => $mother->id]);
    PetTitle::factory()->for($child)->create();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, '"father_id" in') && str_contains($query->sql, '"mother_id" in')) {
            $queries[] = $query->sql;
        }
    });

    $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en');

    expect($queries)->toHaveCount(1);
    expect($queries[0])->not->toContain('"pets".*');
    expect($dogs[0]['offspring'])->toHaveCount(1)->toBe($dogs[1]['offspring']);
    expect($dogs[0]['offspring'][0])->toMatchArray(['id' => $child->id, 'titlesCount' => 1]);
});

test('sport registration skips direct offspring queries even when the dog has offspring', function () {
    $owner = User::factory()->create();
    $parent = Pet::factory()->for($owner)->create();
    Pet::factory()->for($parent->dog)->create(['father_id' => $parent->id]);
    $event = GameEvent::factory()->create(['discipline' => 'agility']);
    $offspringQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$offspringQueries): void {
        if (str_contains($query->sql, 'from "pets"') && str_contains($query->sql, '"father_id" in')
            && str_contains($query->sql, '"mother_id" in')) {
            $offspringQueries[] = $query->sql;
        }
    });

    $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en', $event);

    expect($offspringQueries)->toBeEmpty();
    expect($dogs)->toHaveCount(1);
    expect($dogs[0])->toMatchArray(['id' => $parent->id, 'offspring' => []]);
});

test('regulated registration calculates a division for each dog without loading ancestor trees', function () {
    $owner = User::factory()->create();
    $father = Pet::factory()->create();
    $mother = Pet::factory()->female()->for($father->dog)->create();
    Pet::factory()->count(4)->for($father->dog)->for($owner)->create([
        'father_id' => $father->id, 'mother_id' => $mother->id, 'is_purebred' => true,
        'born_at' => now()->subDays(30), 'event_profile' => ['height_cm' => 40],
    ]);
    $event = GameEvent::factory()->create(['rules' => [
        'version' => 3, 'regulation' => ['version' => 2, 'system' => 'rkf'],
        'stages' => ['approach', 'technical', 'finish'], 'energy_cost' => 20,
    ]]);

    DB::enableQueryLog();
    try {
        $dogs = app(GetGameEvents::class)->registrationDogs($owner, 'en', $event);
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($dogs)->toHaveCount(4);
    foreach ($dogs as $dog) {
        expect($dog['defaultEntryOption'])->toBe('agility_1');
        expect($dog['preparation']['divisionLabel'])->toContain('M');
        expect($dog['preparation']['pedigree']['knownParents'])->toBe(2);
    }
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "pets"') && str_contains($sql, '"father_id"')))->toBeEmpty();
});

test('participants default to the players heat and other heats can be inspected without exposing private plans', function () {
    $owner = User::factory()->create();
    $event = GameEvent::factory()->create();
    $event->update(['rules' => [...$event->rules, 'field_size' => 6]]);
    $own = GameEventEntry::factory()->for($event, 'event')->for($owner)->create(['division' => 'novice:small:heat-2']);
    $opponent = GameEventEntry::factory()->for($event, 'event')->create(['division' => 'novice:small']);
    GameEventEntry::factory()->for($event, 'event')->create(['division' => 'novice:small:heat-10']);
    GameEventEntry::factory()->for($event, 'event')->create(['division' => 'novice:small', 'status' => 'cancelled']);

    $this->actingAs($owner)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->where('event.activeDivision', 'novice:small:heat-2')
            ->where('event.hasOwnEntry', true)->where('event.entryCount', 3)
            ->has('event.divisions', 3)->where('event.divisions.1.key', 'novice:small:heat-2')
            ->has('event.entries', 1)->where('event.entries.0.id', $own->id));
    $this->get(route('game-events.show', ['gameEvent' => $event, 'division' => 'novice:small']))
        ->assertInertia(fn (Assert $page) => $page->where('event.activeDivision', 'novice:small')
            ->has('event.entries', 1)->where('event.entries.0.id', $opponent->id)->where('entry.id', $own->id)
            ->where('event.entries.0.plan.stages', [])->missing('event.entries.0.operation_token')->missing('event.entries.0.snapshot'));
    $this->get(route('game-events.show', ['gameEvent' => $event, 'division' => 'not-a-real-heat']))
        ->assertInertia(fn (Assert $page) => $page->where('event.activeDivision', 'novice:small:heat-2'));
});

test('adding dogs to preparation does not add a query for each dogs skills or sport record', function () {
    $owner = User::factory()->create();
    $event = GameEvent::factory()->create();
    Pet::factory()->for($owner)->count(4)->create();
    $queries = [];
    $diseaseQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries, &$diseaseQueries): void {
        if (str_contains($query->sql, 'from "skills"') || str_contains($query->sql, 'from "pet_sport_records"')) {
            $queries[] = $query->sql;
        }
        if (str_contains($query->sql, 'from "pet_diseases"')) {
            $diseaseQueries[] = $query->sql;
        }
    });

    $this->actingAs($owner)->get(route('game-events.show', $event))->assertInertia(fn (Assert $page) => $page->has('dogs', 4));

    expect($queries)->toHaveCount(2);
    expect($diseaseQueries)->toHaveCount(1);
});

test('freezing a regulated field checks diseases and reads skills once across all entrants', function () {
    $event = GameEvent::factory()->create(['rules' => [
        'version' => 3, 'fee' => 25, 'prizes' => [100, 60, 40], 'energy_cost' => 20, 'field_size' => 8,
        'stages' => ['opening', 'technical', 'finish'], 'regulation' => ['version' => 2, 'system' => 'rkf', 'rank' => 'qualifying', 'format' => 'agility'],
    ]]);
    $entries = GameEventEntry::factory()->count(3)->for($event, 'event')->create([
        'plan' => ['sport_class' => 'agility_1', 'stages' => ['balanced', 'balanced', 'balanced']],
    ]);
    $sick = $entries->first();
    PetDisease::factory()->create(['pet_id' => $sick->pet_id]);
    DB::enableQueryLog();
    try {
        app(GameEventProcessor::class)->processDue($event->closes_at);
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($sick->fresh()->result['reason'])->toBe('events.errors.health');
    expect($event->entries()->where('status', 'frozen')->count())->toBe(2);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "pet_diseases"')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "skills"')))->toHaveCount(1);
});
