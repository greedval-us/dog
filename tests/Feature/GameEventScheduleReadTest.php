<?php

use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

test('reading an empty calendar does not generate the event schedule', function () {
    $this->freezeSecond();
    $player = User::factory()->create(['experience' => '1500']);

    $this->withoutVite()->actingAs($player)->get(route('game-events.index'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page->component('GameEvents')->has('events', 0));

    $this->assertDatabaseCount('game_events', 0);
    $this->assertDatabaseCount('game_event_entries', 0);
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
