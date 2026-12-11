<?php

use App\Jobs\RecoverGameEvents;
use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Services\Events\GameEventMaintenance;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

test('reading an empty calendar does not generate the event schedule', function () {
    $this->freezeSecond();
    $player = User::factory()->create(['experience' => '1500']);

    $this->withoutVite()->actingAs($player)->get(route('game-events.index'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('GameEvents')->has('events', 0));

    $this->assertDatabaseCount('game_events', 0);
    $this->assertDatabaseCount('game_event_entries', 0);
});

test('a missed scheduler tick queues one recovery without processing events in the request', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $player = User::factory()->create();
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $event = GameEvent::factory()->create([
        'closes_at' => now()->addMinute(), 'starts_at' => now()->addMinutes(16), 'ends_at' => now()->addMinutes(26),
    ]);
    $pet = Pet::factory()->for($player)->create();
    $entry = GameEventEntry::factory()->for($event, 'event')->for($player)->for($pet)->create();
    config(['queue.default' => 'redis']);
    Queue::fake([RecoverGameEvents::class]);
    $this->actingAs($player)->get(route('dashboard'))->assertOk();
    Queue::assertNotPushed(RecoverGameEvents::class);

    $this->travel(3)->minutes();
    $this->get(route('dashboard'), ['X-DogLive-Background' => '1'])->assertOk();
    Queue::assertPushed(RecoverGameEvents::class, 1);
    $this->get(route('dashboard'))->assertOk();
    Queue::assertPushed(RecoverGameEvents::class, 1);
    expect($event->fresh()->status)->toBe('registration');

    app()->call([new RecoverGameEvents, 'handle']);
    expect($event->fresh()->status)->toBe('frozen');
    expect($entry->fresh()->snapshot['name'])->toBe($pet->name);
});

test('a stalled queue lets a subsequent visit process one overdue event after the response', function (string $connection) {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $player = User::factory()->create();
    $events = collect([2, 1])->map(fn (int $hours): GameEvent => GameEvent::factory()->create([
        'closes_at' => now()->subHours($hours),
        'starts_at' => now()->subHours($hours)->addMinutes(15),
        'ends_at' => now()->subHours($hours)->addMinutes(25),
    ]));
    config(['queue.default' => $connection]);
    Queue::fake([RecoverGameEvents::class]);

    $this->actingAs($player)->get(route('dashboard'))->assertOk();
    $this->travel(59)->seconds();
    $this->get(route('dashboard'))->assertOk();
    expect($events[0]->fresh()->status)->toBe('registration');

    $this->travel(2)->seconds();
    $this->get(route('dashboard'), ['X-DogLive-Background' => '1'])->assertOk();
    expect($events[0]->fresh()->status)->toBe('cancelled')
        ->and($events[1]->fresh()->status)->toBe('registration');
    $this->assertDatabaseCount('game_events', 2);
})->with(['redis', 'sync']);

test('a visit hours later resumes recovery without starting another waiting period', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $player = User::factory()->create();
    $event = GameEvent::factory()->create();
    $this->actingAs($player)->get(route('dashboard'))->assertOk();

    $this->travel(2)->hours();
    $this->get(route('dashboard'))->assertOk();
    expect($event->fresh()->status)->toBe('cancelled');
    $this->assertDatabaseCount('game_events', 1);
});

test('calendar recovery resumes in bounded portions until shows, finals and rosters are ready', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);
    $player = User::factory()->create(['experience' => '1500']);
    $this->actingAs($player)->get(route('game-events.index'))->assertInertia(fn (Assert $page) => $page
        ->has('events', 0)->where('calendarRefreshing', true));
    $this->travel(61)->seconds();
    $this->get(route('game-events.index'))->assertOk();
    $firstCount = GameEvent::query()->count();
    expect($firstCount)->toBeGreaterThan(0)->toBeLessThanOrEqual(16);

    $maintenance = app(GameEventMaintenance::class);
    for ($pass = 0; $pass < 80 && GameEventMaintenance::needsRecovery(); $pass++) {
        $maintenance->recover(limit: 1);
    }

    expect(GameEventMaintenance::needsRecovery())->toBeFalse();
    $show = GameEvent::query()->where('discipline', 'conformation')
        ->where('rules->regulation->specialShow', 'eurasia')->latest('starts_at')->firstOrFail();
    expect($show->rules['starting_npc_count'])->toBeInt()
        ->and(GameEvent::query()->where('rules->linked_show_id', $show->id)->count())->toBe(3);
    $count = GameEvent::query()->count();
    $this->get(route('game-events.index'))->assertInertia(fn (Assert $page) => $page
        ->where('calendarRefreshing', false)->has('events.0'));
    $this->artisan('events:process')->assertSuccessful();
    expect(GameEvent::query()->count())->toBe($count);
});

test('changing rules during recovery restarts the calendar before reporting success', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $maintenance = app(GameEventMaintenance::class);
    $maintenance->recover(limit: 1);
    $event = GameEvent::query()->oldest('id')->firstOrFail();
    $version = $event->rules['regulation']['version'] + 1;

    config(['event_regulations.version' => $version]);
    $maintenance->recover(limit: 1);

    expect($event->fresh()->rules['regulation']['version'])->toBe($version)
        ->and(GameEventMaintenance::needsRecovery())->toBeTrue();
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect(GameEventMaintenance::needsRecovery())->toBeFalse();
});

test('recovery processes one chronological batch and rebuilds the calendar after catching up', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    config(['game-events.processing.background_batch_size' => 1]);
    $events = collect([1, 2])->map(fn (int $hours): GameEvent => GameEvent::factory()->create([
        'closes_at' => now()->subHours($hours),
        'starts_at' => now()->subHours($hours)->addMinutes(15),
        'ends_at' => now()->subHours($hours)->addMinutes(25),
    ]));

    app()->call([new RecoverGameEvents, 'handle']);
    expect($events[1]->fresh()->status)->toBe('cancelled')
        ->and($events[0]->fresh()->status)->toBe('registration');
    $this->assertDatabaseCount('game_events', 2);

    app()->call([new RecoverGameEvents, 'handle']);
    expect($events[0]->fresh()->status)->toBe('cancelled')
        ->and(GameEvent::query()->where('closes_at', '>', now())->exists())->toBeTrue();
});

test('a queued recovery yields to a scheduler that has already resumed', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $event = GameEvent::factory()->create([
        'closes_at' => now()->subMinute(), 'starts_at' => now()->addMinutes(14), 'ends_at' => now()->addMinutes(24),
    ]);

    app()->call([new RecoverGameEvents, 'handle']);
    expect($event->fresh()->status)->toBe('registration');
});

test('reading an event does not initialize its roster', function () {
    $this->freezeSecond();
    Dog::factory()->create();
    $player = User::factory()->create(['experience' => '1500']);
    $event = GameEvent::factory()->create();
    $rules = $event->rules;

    $this->withoutVite()->actingAs($player)->get(route('game-events.show', $event))->assertOk();

    $this->assertDatabaseCount('game_event_entries', 0);
    expect($event->fresh()->rules)->toBe($rules);
});

test('loading optional career suggestions does not generate the event schedule', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create();
    $initial = $this->withoutVite()->actingAs($pet->user)->get(route('dashboard'))->assertOk();

    $this->withHeaders([
        'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'career',
        'X-Inertia-Version' => $initial->viewData('page')['version'],
    ])->get(route('dashboard'))->assertOk()->assertJsonPath('props.career.petId', $pet->id);

    $this->assertDatabaseCount('game_events', 0);
    $this->assertDatabaseCount('game_event_entries', 0);
});

test('background event processing bootstraps an empty calendar and can repeat', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $this->artisan('events:process')->assertSuccessful();
    $count = GameEvent::query()->count();
    expect($count)->toBeGreaterThan(0);
    expect(GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily')
        ->whereDate('starts_at', '2026-10-11')->exists())->toBeTrue();

    $this->artisan('events:process')->assertSuccessful();

    expect(GameEvent::query()->count())->toBe($count);
});

test('background processing repairs invalid legacy roster counts outside the generated calendar', function (mixed $storedCount) {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    Dog::factory()->create();
    $event = GameEvent::factory()->create([
        'discipline' => 'agility', 'starts_at' => now()->addDays(30)->setTime(23, 17),
        'closes_at' => now()->addDays(30)->setTime(23, 2), 'ends_at' => now()->addDays(30)->setTime(23, 27),
    ]);
    $event->update(['rules' => [...$event->rules, 'starting_npc_count' => $storedCount]]);

    $this->artisan('events:process')->assertSuccessful();

    $target = $event->fresh()->rules['starting_npc_count'];
    expect($target)->toBeInt()->toBeGreaterThan(0);
    $ids = $event->entries()->where('is_npc', true)->orderBy('id')->pluck('id')->all();
    expect($ids)->toHaveCount($target);

    $this->artisan('events:process')->assertSuccessful();
    expect($event->entries()->where('is_npc', true)->orderBy('id')->pluck('id')->all())->toBe($ids);
})->with([-1, 'broken', '4', 1.5]);

test('minute ticks process deadlines cheaply and extend the calendar at local midnight', function () {
    $this->travelTo('2026-10-04 20:56:00 UTC');
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $daily = GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily');
    expect((clone $daily)->whereDate('starts_at', '2026-10-11')->exists())->toBeTrue();
    expect((clone $daily)->whereDate('starts_at', '2026-10-12')->exists())->toBeFalse();

    $this->travelTo('2026-10-04 20:57:00 UTC');
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
        expect(count(DB::getQueryLog()))->toBeLessThan(12);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $due = GameEvent::factory()->create(['closes_at' => now()->addMinute(), 'starts_at' => now()->addMinutes(16), 'ends_at' => now()->addMinutes(26)]);
    $this->travel(1)->minute();
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect($due->fresh()->status)->toBe('cancelled');

    $this->travelTo('2026-10-04 21:00:00 UTC');
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect((clone $daily)->whereDate('starts_at', '2026-10-12')->exists())->toBeTrue();
});

test('scheduled processing picks up new rules and newly recognized breeds within the same day', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $breed = Dog::factory()->create(['event_profile' => ['recognized_rkf' => false]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $event = GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily')->firstOrFail();
    $newVersion = $event->rules['regulation']['version'] + 1;
    config(['event_regulations.version' => $newVersion]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect($event->fresh()->rules['regulation']['version'])->toBe($newVersion);

    $breedShows = GameEvent::query()->where('discipline', 'conformation')->where('rules->regulation->breedId', $breed->id)
        ->whereIn('rules->regulation->specialShow', ['national_club', 'national_breed']);
    expect((clone $breedShows)->exists())->toBeFalse();
    $breed->update(['event_profile' => [...$breed->event_profile, 'recognized_rkf' => true]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect((clone $breedShows)->exists())->toBeTrue();
});

test('recognizing an earlier breed preserves booked times and gives each breed one show per day', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    config(['game-events.special_calendar.days_ahead' => 1]);
    $first = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);
    $middle = Dog::factory()->create(['event_profile' => ['recognized_rkf' => false]]);
    $last = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $shows = GameEvent::query()->where('discipline', 'conformation')
        ->whereIn('rules->regulation->specialShow', ['national_club', 'national_breed']);
    $booked = (clone $shows)->where('rules->regulation->breedId', $last->id)->oldest('starts_at')->firstOrFail();
    $entry = GameEventEntry::factory()->for($booked, 'event')->create();

    $middle->update(['event_profile' => ['recognized_rkf' => true]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $this->artisan('events:process')->assertSuccessful();

    foreach (['2026-10-04', '2026-10-05'] as $date) {
        $ids = (clone $shows)->whereDate('starts_at', $date)->get()->pluck('rules.regulation.breedId')->all();
        expect($ids)->toEqualCanonicalizing([$first->id, $middle->id, $last->id]);
    }
    expect($booked->fresh()->starts_at)->toEqual($booked->starts_at)
        ->and($entry->fresh()->event->rules['regulation']['breedId'])->toBe($last->id);
});

test('a regulation upgrade reaches empty linked rings and preserves a ring with an entry', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $show = GameEvent::query()->where('discipline', 'conformation')->where('frequency', 'daily')->oldest('starts_at')->firstOrFail();
    $rings = GameEvent::query()->where('rules->linked_show_id', $show->id)->get()->keyBy('discipline');
    $booked = $rings['couple'];
    $entry = GameEventEntry::factory()->for($booked, 'event')->create();
    $version = $show->rules['regulation']['version'] + 1;

    config(['event_regulations.version' => $version]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();

    expect($show->fresh()->rules['regulation']['version'])->toBe($version)
        ->and($booked->fresh()->rules)->toBe($booked->rules)
        ->and($entry->fresh()->game_event_id)->toBe($booked->id);
    foreach (['progeny', 'breeders'] as $discipline) {
        $ring = $rings[$discipline]->fresh();
        expect($ring->rules['regulation']['version'])->toBe($version)
            ->and($ring->rules['regulation']['format'])->toBe($discipline.'_ring')
            ->and($ring->rules['linked_show_id'])->toBe($show->id)
            ->and($ring->seed)->toBe($rings[$discipline]->seed);
    }
});

test('a failed calendar preparation can finish on the next scheduled tick', function () {
    $this->travelTo('2026-10-04 06:00:00 UTC');
    $attempted = 0;
    GameEvent::creating(function () use (&$attempted): void {
        if (++$attempted === 2) {
            throw new RuntimeException('Interrupted calendar preparation');
        }
    });
    expect(fn () => Artisan::call('events:process', ['--scheduled' => true]))->toThrow(RuntimeException::class, 'Interrupted calendar preparation');

    $this->travel(1)->minute();
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect(GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily')
        ->whereDate('starts_at', '2026-10-11')->exists())->toBeTrue();
});
