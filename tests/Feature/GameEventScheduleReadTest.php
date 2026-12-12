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

test('sparse recovery reaches exhibitions across local midnights and finishes the current horizon', function () {
    $maintenance = app(GameEventMaintenance::class);
    foreach ([4, 5, 6] as $day) {
        foreach ([1, 7, 13, 19] as $hour) {
            $this->travelTo(sprintf('2026-10-%02d %02d:00:00 Europe/Moscow', $day, $hour));
            $maintenance->recover(limit: 1);
        }
    }

    $show = GameEvent::query()->where('discipline', 'conformation')->where('closes_at', '>', now())->firstOrFail();
    expect(GameEvent::query()->where('rules->linked_show_id', $show->id)->count())->toBe(3);
    for ($pass = 0; $pass < 120 && GameEventMaintenance::needsRecovery(); $pass++) {
        $maintenance->recover(limit: 1);
    }

    expect(GameEventMaintenance::needsRecovery())->toBeFalse();
    expect(GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily')
        ->whereDate('starts_at', '2026-10-13')->exists())->toBeTrue();
});

test('a long pause allows a bounded chronological catch-up and the next poll returns to one event', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $events = collect(range(68, 1))->map(fn (int $minutes): GameEvent => GameEvent::factory()->create([
        'closes_at' => now()->subMinutes($minutes + 25), 'starts_at' => now()->subMinutes($minutes + 10),
        'ends_at' => now()->subMinutes($minutes),
    ]));
    $maintenance = app(GameEventMaintenance::class);
    $maintenance->recover(limit: 1);
    $this->travel(6)->hours();
    $maintenance->recover(limit: 1);

    $pending = GameEvent::query()->whereKey($events->pluck('id')->all())->where('status', 'registration')->orderBy('starts_at');
    expect((clone $pending)->pluck('id')->all())->toBe($events->take(-3)->pluck('id')->all());
    $this->travel(30)->seconds();
    $maintenance->recover(limit: 1);
    expect($pending->pluck('id')->all())->toBe($events->take(-2)->pluck('id')->all());
});

test('four recovery visits per day keep daily events available and settle expired events for 22 days', function () {
    $maintenance = app(GameEventMaintenance::class);
    $missing = [];
    $overdue = [];
    foreach (range(4, 25) as $day) {
        foreach ([1, 7, 13, 19] as $hour) {
            $this->travelTo(sprintf('2026-10-%02d %02d:00:00 Europe/Moscow', $day, $hour));
            $maintenance->recover(limit: 1);
        }
        if (! GameEvent::query()->where('frequency', 'daily')->where('status', 'registration')->where('closes_at', '>', now())->exists()) {
            $missing[] = $day;
        }
        $overdue[] = GameEvent::query()->whereIn('status', ['registration', 'frozen'])->where('ends_at', '<=', now())->count();
    }

    expect($missing)->toBe([])
        ->and(max($overdue))->toBe(0);
});

test('a fee update reaches the show and all unbooked rings together before the shared deadline', function () {
    $this->travelTo('2026-10-07 14:40:00 UTC');
    $maintenance = app(GameEventMaintenance::class);
    $maintenance->run(true);
    $show = GameEvent::query()->where('discipline', 'conformation')->where('frequency', 'daily')
        ->where('closes_at', now()->addMinutes(5))->firstOrFail();
    $rings = GameEvent::query()->where('rules->linked_show_id', $show->id);
    $this->travel(3)->minutes();
    config(['game-events.frequencies.daily.fee' => 41]);
    for ($pass = 0; $pass < 4; $pass++) {
        $maintenance->recover(limit: 1);
        expect((clone $rings)->where('rules->fee', $show->fresh()->rules['fee'])->count())->toBe(3);
    }
    expect($show->fresh()->rules['fee'])->toBe(41);
    $this->travel(3)->minutes();
    $maintenance->run(true);
    expect($rings->where('rules->fee', 41)->count())->toBe(3);
});

test('a show published one minute before registration closes already has all its rings', function () {
    $this->travelTo('2026-10-07 14:44:00 UTC');
    $maintenance = app(GameEventMaintenance::class);
    for ($pass = 0; $pass < 4; $pass++) {
        $maintenance->recover(limit: 1);
    }

    $show = GameEvent::query()->where('discipline', 'conformation')->where('frequency', 'daily')
        ->where('closes_at', now()->addMinute())->firstOrFail();
    $rings = GameEvent::query()->where('rules->linked_show_id', $show->id);
    expect((clone $rings)->where('closes_at', $show->closes_at)->pluck('discipline')->all())
        ->toEqualCanonicalizing(['progeny', 'couple', 'breeders']);
    $this->travel(2)->minutes();
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    expect($rings->count())->toBe(3);
});

test('a failed ring creation rolls back the show and its other rings before retrying', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $maintenance = app(GameEventMaintenance::class);
    $interrupt = true;
    GameEvent::creating(function (GameEvent $event) use (&$interrupt): void {
        if ($interrupt && $event->discipline === 'couple') {
            $interrupt = false;
            throw new RuntimeException('Interrupted ring creation');
        }
    });

    expect(fn () => $maintenance->run(true))->toThrow(RuntimeException::class, 'Interrupted ring creation');
    expect(GameEvent::query()->whereIn('discipline', ['conformation', 'progeny', 'couple', 'breeders'])->exists())->toBeFalse();
    $maintenance->run(true);
    $show = GameEvent::query()->where('discipline', 'conformation')->oldest('id')->firstOrFail();
    expect(GameEvent::query()->where('rules->linked_show_id', $show->id)->count())->toBe(3);
});

test('a fee change updates unbooked events and rings without a regulation version change', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $daily = GameEvent::query()->where('frequency', 'daily');
    $agility = (clone $daily)->where('discipline', 'agility')->orderBy('starts_at')->take(2)->get();
    $entry = GameEventEntry::factory()->for($agility[0], 'event')->create(['fee' => 25]);
    $participants = $agility[1]->entries()->orderBy('id')->pluck('id')->all();
    expect($participants)->not->toBeEmpty();
    $show = (clone $daily)->where('discipline', 'conformation')->oldest('starts_at')->firstOrFail();
    $rings = GameEvent::query()->where('rules->linked_show_id', $show->id);
    $bookedRing = (clone $rings)->where('discipline', 'couple')->firstOrFail();
    GameEventEntry::factory()->for($bookedRing, 'event')->create(['fee' => 25]);

    config(['game-events.frequencies.daily.fee' => 41]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();

    expect($agility[0]->fresh()->rules['fee'])->toBe(25)
        ->and($entry->fresh()->fee)->toBe(25)
        ->and($agility[1]->fresh()->rules['fee'])->toBe(41)
        ->and($agility[1]->entries()->orderBy('id')->pluck('id')->all())->toBe($participants)
        ->and($show->fresh()->rules['fee'])->toBe(41)
        ->and($bookedRing->fresh()->rules['fee'])->toBe(25)
        ->and($rings->where('rules->fee', 41)->count())->toBe(2);
});

test('reverting a fee during partial recovery repairs the already updated registrations', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    $maintenance = app(GameEventMaintenance::class);
    $maintenance->run(true);
    $event = GameEvent::query()->where('discipline', 'agility')->where('frequency', 'daily')->oldest('starts_at')->firstOrFail();
    $this->travel(3)->minutes();
    config(['game-events.frequencies.daily.fee' => 41]);
    $maintenance->recover(limit: 1);
    expect($event->fresh()->rules['fee'])->toBe(41);

    config(['game-events.frequencies.daily.fee' => 25]);
    $maintenance->run(true);
    expect($event->fresh()->rules['fee'])->toBe(25);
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

test('calendar settings control daily coverage, judge rotation and reserved monthly show times', function () {
    $this->travelTo('2026-10-04 03:00:00 UTC');
    config([
        'game-events.regulation_calendar.epoch' => '2026-10-04',
        'game-events.regulation_calendar.days_ahead' => 1,
        'game-events.regulation_calendar.judge_rotation_days' => 1,
        'game-events.regulation_calendar.weekly_time' => '17:15',
        'game-events.regulation_calendar.monthly_time' => '10:00',
        'game-events.special_calendar.days_ahead' => 0,
        'game-events.special_calendar.reserved_times' => ['10:01'],
    ]);
    $breed = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);

    $this->artisan('events:process')->assertSuccessful();

    $sport = GameEvent::query()->where('discipline', 'agility')->oldest('starts_at')->get();
    $daily = $sport->where('frequency', 'daily');
    expect($daily->pluck('rules.regulation.judgeId')->all())->toBe(['virtual-judge-1', 'virtual-judge-3'])
        ->and($sport->firstWhere('frequency', 'weekly')->starts_at->setTimezone('Europe/Moscow')->format('Y-m-d H:i'))->toBe('2026-10-04 17:15')
        ->and($sport->firstWhere('frequency', 'monthly')->starts_at->setTimezone('Europe/Moscow')->format('Y-m-d H:i'))->toBe('2026-10-31 10:00');
    $show = GameEvent::query()->where('discipline', 'conformation')->where('frequency', 'monthly')
        ->where('rules->regulation->breedId', $breed->id)->sole();
    expect($show->starts_at->setTimezone('Europe/Moscow')->format('Y-m-d H:i'))->toBe('2026-10-04 10:02')
        ->and($show->rules['regulation'])->toMatchArray(['system' => 'rkf', 'country' => 'RU', 'region' => 'moscow']);
    $rings = GameEvent::query()->where('rules->linked_show_id', $show->id)->get();
    expect($rings)->toHaveCount(3);
    foreach ($rings as $ring) {
        expect($ring->rules['stages'])->toBe(['type', 'uniformity', 'movement'])
            ->and($ring->rules['regulation']['region'])->toBe('moscow');
    }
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
    $published = GameEvent::query()->where('rules->linked_show_id', $booked->id)->oldest('starts_at')->get();

    config(['game-events.progeny_ring.delay_minutes' => 9]);
    $middle->update(['event_profile' => ['recognized_rkf' => true]]);
    $this->artisan('events:process', ['--scheduled' => true])->assertSuccessful();
    $this->artisan('events:process')->assertSuccessful();

    foreach (['2026-10-04', '2026-10-05'] as $date) {
        $ids = (clone $shows)->whereDate('starts_at', $date)->get()->pluck('rules.regulation.breedId')->all();
        expect($ids)->toEqualCanonicalizing([$first->id, $middle->id, $last->id]);
    }
    expect($booked->fresh()->starts_at)->toEqual($booked->starts_at)
        ->and($entry->fresh()->event->rules['regulation']['breedId'])->toBe($last->id);
    $added = (clone $shows)->where('rules->regulation->breedId', $middle->id)->oldest('starts_at')->firstOrFail();
    $newRings = GameEvent::query()->where('rules->linked_show_id', $added->id)->oldest('starts_at')->get();
    expect($newRings->pluck('discipline')->all())->toBe(['progeny', 'couple', 'breeders']);
    foreach ($published as $index => $ring) {
        expect($ring->fresh()->starts_at)->toEqual($ring->starts_at)
            ->and($newRings[$index]->starts_at)->toEqual($ring->starts_at->addMinute());
    }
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
