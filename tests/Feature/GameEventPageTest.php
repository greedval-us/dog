<?php

use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Queries\GetGameEvents;
use App\Modules\Pets\Services\Events\GameEventSchedule;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
});

test('event registration and calendar require authentication', function () {
    $event = GameEvent::factory()->create();

    $this->get(route('game-events.index'))->assertRedirect(route('login'));
    $this->post(route('game-events.register', $event))->assertRedirect(route('login'));
    $this->assertDatabaseCount('game_event_entries', 0);
});

test('the calendar rejects a cursor for a different chronological feed', function () {
    $cursor = new Cursor(['occurred_at' => now()->toDateTimeString(), 'id' => 1]);

    $this->actingAs(User::factory()->create())->getJson(route('game-events.index', ['cursor' => $cursor->encode()]))
        ->assertUnprocessable()->assertJsonValidationErrors(['starts_at']);
});

test('the calendar filters monthly shows and does not expose the event random seed', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    app(GameEventSchedule::class)->ensureUpcoming();

    $response = $this->actingAs($user)->get(route('game-events.index', ['frequency' => 'monthly', 'kind' => 'exhibition']))
        ->assertInertia(fn (Assert $page) => $page->component('GameEvents')
            ->has('events')->where('events.0.frequency', 'monthly')
            ->where('filters.kind', 'exhibition')->missing('events.0.seed')
            ->where('events.0.participationRules', ['playerDailyLimit' => 3, 'petDailyLimit' => 2, 'petRestHours' => 2])
            ->missing('dogs')->missing('equipment')->missing('disciplines'));

    $events = collect($response->viewData('page')['props']['events']);
    expect($events)->not->toBeEmpty();
    expect($events->every(fn (array $event): bool => $event['frequency'] === 'monthly'
        && in_array($event['discipline'], ['conformation', 'progeny', 'couple', 'breeders'], true)))->toBeTrue();
});

test('my entries limits the calendar to the current player and respects the selected event type', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    $active = GameEventEntry::factory()->for($player)->create();
    GameEventEntry::factory()->for($player)->for(GameEvent::factory()->create(['discipline' => 'conformation']), 'event')->create();
    GameEventEntry::factory()->for($player)->for(GameEvent::factory()->create(['discipline' => 'canicross']), 'event')->create(['status' => 'cancelled']);
    GameEventEntry::factory()->for(GameEvent::factory()->create(['discipline' => 'nosework']), 'event')->create();

    $this->actingAs($player)->get(route('game-events.index', ['mine' => 1, 'kind' => 'competition']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.mine', true)->where('filters.kind', 'competition')
            ->has('events', 1)->where('events.0.id', $active->game_event_id)->where('events.0.hasOwnEntry', true));
});

test('the first calendar page includes the nearest open registration for disciplines beyond the current cursor', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    GameEvent::factory()->count(30)->sequence(fn (Sequence $row): array => [
        'starts_at' => now()->addMinutes(60 + $row->index),
        'ends_at' => now()->addMinutes(100 + $row->index),
    ])->create();

    $lateEvent = fn (int $hours, array $overrides = []): GameEvent => GameEvent::factory()->create([
        'discipline' => 'nosework', 'starts_at' => now()->addHours($hours), 'ends_at' => now()->addHours($hours + 1),
        ...$overrides,
    ]);
    $alreadyEntered = $lateEvent(2);
    GameEventEntry::factory()->for($alreadyEntered, 'event')->for($player)->create();
    $lateEvent(3, ['registration_opens_at' => now()->addHour(), 'closes_at' => now()->addHours(2)]);
    $nextOpen = $lateEvent(4);
    $later = $lateEvent(5);
    $lateEvent(6, ['discipline' => 'conformation']);

    $calendar = app(GetGameEvents::class);
    $filters = ['kind' => 'competition'];
    $first = $calendar->index($player, $filters);
    expect($first['events'])->toHaveCount(30);
    expect(array_column($first['openEventPreviews'], 'id'))->toBe([$nextOpen->id]);
    expect($first['openEventPreviews'][0]['canRegister'])->toBeTrue();

    $this->actingAs($player)->get(route('game-events.index', [...$filters, 'cursor' => $first['nextCursor']]))
        ->assertInertia(fn (Assert $page) => $page->where('events.0.id', $alreadyEntered->id));

    $second = $calendar->index($player, $filters, Cursor::fromEncoded($first['nextCursor']));
    expect(array_column($second['events'], 'id'))->toContain($alreadyEntered->id, $nextOpen->id, $later->id);
    expect($second['openEventPreviews'])->toBeEmpty();
    expect($second['nextCursor'])->toBeNull();
});

test('event participation rules use server configuration and remain present during partial polling', function () {
    $this->freezeTime();
    config(['game-events.daily_limit' => 7, 'game-events.pet_daily_limit' => 5, 'game-events.pet_rest_hours' => 4]);
    $user = User::factory()->create();
    $event = GameEvent::factory()->create();

    $initial = $this->actingAs($user)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->component('GameEventShow')
            ->where('event.participationRules', ['playerDailyLimit' => 7, 'petDailyLimit' => 5, 'petRestHours' => 4]));

    $this->withHeaders([
        'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'GameEventShow', 'X-Inertia-Partial-Data' => 'event,entry,serverNow',
        'X-Inertia-Version' => $initial->viewData('page')['version'],
    ])->get(route('game-events.show', $event))
        ->assertJsonPath('props.event.participationRules', ['playerDailyLimit' => 7, 'petDailyLimit' => 5, 'petRestHours' => 4])
        ->assertJsonMissingPath('props.dogs')->assertJsonMissingPath('props.equipment');
});

test('background maintenance initializes entrants once and repeated event reads preserve them', function () {
    $this->freezeSecond();
    Dog::factory()->create();
    $event = GameEvent::factory()->create();
    app(GameEventSchedule::class)->ensureUpcoming();
    $eventCount = GameEvent::query()->count();
    $this->actingAs(User::factory()->create())->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->where('event.entryCount', 4));
    $ids = $event->entries()->orderBy('id')->pluck('id')->all();
    $this->get(route('game-events.show', $event))->assertOk();

    expect($event->entries()->orderBy('id')->pluck('id')->all())->toBe($ids);
    $this->assertDatabaseCount('game_events', $eventCount);
});

test('background maintenance prepares existing virtual show dogs for finals only while registration is open', function (bool $registrationOpen) {
    $this->freezeSecond();
    $breed = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);
    $show = GameEvent::factory()->state(fn (array $attributes): array => [
        'discipline' => 'conformation', 'closes_at' => $registrationOpen ? now()->addMinutes(45) : now()->subMinute(),
        'rules' => [...$attributes['rules'], 'version' => 3, 'stages' => ['type', 'structure', 'movement'], 'starting_npc_count' => 4,
            'regulation' => ['system' => 'rkf', 'version' => 2, 'format' => 'conformation', 'rank' => 'cac_cf']],
    ])->create();
    $playerEntry = GameEventEntry::factory()->for($show, 'event')->create();
    $playerState = $playerEntry->fresh()->getAttributes();
    $bots = GameEventEntry::factory()->count(3)->for($show, 'event')->sequence(fn (Sequence $slot): array => [
        'is_npc' => true, 'user_id' => null, 'pet_id' => null, 'fee' => 0,
        'division' => 'open:breed-'.$breed->id.':male', 'plan' => ['exhibition_class' => 'open', 'stages' => ['balanced', 'balanced', 'balanced']],
        'snapshot' => ['name' => 'Show dog '.$slot->index, 'owner_name' => 'Kennel'.$slot->index, 'breed_id' => $breed->id],
    ])->create();

    app(GameEventSchedule::class)->ensureUpcoming();
    $this->actingAs(User::factory()->create())->get(route('game-events.show', $show))
        ->assertInertia(fn (Assert $page) => $page->where('event.entryCount', 4));
    $after = $show->entries()->where('is_npc', true)->orderBy('id')->get();
    expect($playerEntry->fresh()->getAttributes())->toBe($playerState)
        ->and($after->modelKeys())->toBe($bots->modelKeys())
        ->and($after->pluck('snapshot.name')->all())->toBe($bots->pluck('snapshot.name')->all());
    if ($registrationOpen) {
        expect($after->pluck('snapshot.show_family.family')->filter()->count())->toBe(3)
            ->and($after->pluck('snapshot.show_family.family')->unique()->count())->toBe(1);
    } else {
        expect($after->pluck('snapshot.show_family')->filter())->toBeEmpty();
    }

    $this->get(route('game-events.show', $show))->assertOk();
    expect($show->entries()->where('is_npc', true)->orderBy('id')->get()->pluck('snapshot')->all())
        ->toBe($after->pluck('snapshot')->all());
})->with(['registration open' => true, 'registration already closed' => false]);

test('an entry can be registered edited and cancelled with its full fee returned', function () {
    $this->freezeTime();
    $user = User::factory()->create(['coins' => 200]);
    $pet = Pet::factory()->for($user)->create();
    $event = GameEvent::factory()->create();
    $payload = ['pet_id' => $pet->id, 'fee' => 25, 'token' => (string) Str::uuid(), 'plan' => ['stages' => ['careful', 'balanced', 'bold']], 'gear_ids' => []];

    $this->actingAs($user)->post(route('game-events.register', $event), $payload)->assertRedirect(route('game-events.show', $event));
    $entry = GameEventEntry::query()->where('user_id', $user->id)->sole();
    expect($user->fresh()->coins)->toBe(175);
    $this->put(route('game-events.update', $event), ['plan' => ['stages' => ['bold', 'careful', 'balanced']], 'gear_ids' => []])->assertRedirect();
    expect($entry->fresh()->plan['stages'])->toBe(['bold', 'careful', 'balanced']);
    $this->post(route('game-events.cancel', $event))->assertRedirect();
    $this->post(route('game-events.cancel', $event))->assertRedirect();

    expect($user->fresh()->coins)->toBe(200);
    expect($entry->fresh()->status)->toBe('cancelled');
    $this->assertDatabaseCount('currency_transactions', 2);
    $this->get(route('game-events.show', $event))->assertInertia(fn (Assert $page) => $page->where('entry.status', 'cancelled')->where('event.canRegister', false));
});

test('another player cannot register a dog or change its entry', function () {
    $this->freezeTime();
    $owner = User::factory()->create(['coins' => 200]);
    $other = User::factory()->create(['coins' => 200]);
    $pet = Pet::factory()->for($owner)->create();
    $event = GameEvent::factory()->create();
    $payload = ['pet_id' => $pet->id, 'fee' => 25, 'token' => (string) Str::uuid(), 'plan' => ['stages' => ['balanced', 'balanced', 'balanced']], 'gear_ids' => []];

    $this->actingAs($other)->post(route('game-events.register', $event), $payload)->assertNotFound();
    $this->put(route('game-events.update', $event), $payload)->assertNotFound();
    $this->post(route('game-events.cancel', $event))->assertNotFound();

    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
    expect($other->fresh()->coins)->toBe(200);
});

test('a zero registration fee fails validation before admission', function () {
    $user = User::factory()->create(['coins' => 200]);
    $pet = Pet::factory()->for($user)->create();
    $event = GameEvent::factory()->create();

    $this->actingAs($user)->post(route('game-events.register', $event), [
        'pet_id' => $pet->id, 'fee' => 0, 'token' => (string) Str::uuid(),
        'plan' => ['stages' => ['balanced', 'balanced', 'balanced']], 'gear_ids' => [],
    ])->assertSessionHasErrors('fee');

    $this->assertDatabaseMissing('game_event_entries', ['user_id' => $user->id]);
    expect($user->fresh()->coins)->toBe(200);
});

test('invalid stage decisions are rejected without charging an entry fee', function () {
    $user = User::factory()->create(['coins' => 200]);
    $pet = Pet::factory()->for($user)->create();
    $event = GameEvent::factory()->create();

    $this->actingAs($user)->post(route('game-events.register', $event), [
        'pet_id' => $pet->id, 'fee' => 25, 'token' => (string) Str::uuid(),
        'plan' => ['stages' => ['impossible', 'bold', 'careful']], 'gear_ids' => [],
    ])->assertSessionHasErrors('plan.stages.0');

    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('an expected insufficient funds refusal returns the localized event error without an entry', function () {
    $this->freezeTime();
    $user = User::factory()->create(['coins' => 24]);
    $pet = Pet::factory()->for($user)->create();
    $event = GameEvent::factory()->create();

    $this->actingAs($user)->post(route('game-events.register', $event), [
        'pet_id' => $pet->id, 'fee' => 25, 'token' => (string) Str::uuid(),
        'plan' => ['stages' => ['careful', 'balanced', 'bold']], 'gear_ids' => [],
    ])->assertSessionHasErrors(['event' => __('events.errors.funds')]);

    $this->assertDatabaseHas('users', ['id' => $user->id, 'coins' => 24]);
    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('an unexpected registration write failure is reported as a server error and rolls back the fee', function () {
    $this->freezeTime();
    $user = User::factory()->create(['coins' => 200]);
    $pet = Pet::factory()->for($user)->create();
    $event = GameEvent::factory()->create();
    DB::unprepared("CREATE FUNCTION reject_event_registration() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''Simulated registration failure''; END'; CREATE TRIGGER reject_event_registration BEFORE INSERT ON game_event_entries FOR EACH ROW EXECUTE FUNCTION reject_event_registration()");
    Exceptions::fake([QueryException::class]);

    $this->actingAs($user)->post(route('game-events.register', $event), [
        'pet_id' => $pet->id, 'fee' => 25, 'token' => (string) Str::uuid(),
        'plan' => ['stages' => ['careful', 'balanced', 'bold']], 'gear_ids' => [],
    ])->assertInternalServerError();

    Exceptions::assertReported(QueryException::class);
    $this->assertDatabaseHas('users', ['id' => $user->id, 'coins' => 200]);
    $this->assertDatabaseCount('game_event_entries', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('invalid preparation updates preserve the registered plan and equipment', function () {
    $this->freezeTime();
    $user = User::factory()->create(['coins' => 200]);
    $entry = GameEventEntry::factory()->for($user)->create();
    $originalPlan = $entry->plan;

    $this->actingAs($user)->put(route('game-events.update', $entry->event), [
        'plan' => ['stages' => ['impossible', 'bold', 'careful']], 'gear_ids' => [10, 10],
    ])->assertSessionHasErrors(['plan.stages.0', 'gear_ids.0', 'gear_ids.1']);

    expect($entry->fresh()->plan)->toBe($originalPlan);
    expect($entry->fresh()->gear_ids)->toBe([]);
    expect($user->fresh()->coins)->toBe(200);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('closed entry operations return a localized error without changing the entry or wallet', function (string $method, string $route) {
    $this->freezeTime();
    $user = User::factory()->create(['coins' => 200]);
    $event = GameEvent::factory()->create(['status' => 'frozen']);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($user)->create(['status' => 'frozen']);
    $payload = ['pet_id' => $entry->pet_id, 'fee' => 25, 'token' => (string) Str::uuid(), 'plan' => ['stages' => ['balanced', 'balanced', 'balanced']], 'gear_ids' => []];

    $this->actingAs($user)->call($method, route($route, $event), $payload)
        ->assertSessionHasErrors(['event' => __('events.errors.closed')]);

    expect($entry->fresh()->status)->toBe('frozen');
    expect($user->fresh()->coins)->toBe(200);
    expect(GameEventEntry::query()->where('is_npc', false)->count())->toBe(1);
    $this->assertDatabaseCount('currency_transactions', 0);
})->with([
    'registration' => ['POST', 'game-events.register'],
    'preparation update' => ['PUT', 'game-events.update'],
    'cancellation' => ['POST', 'game-events.cancel'],
]);

test('the event page presents frozen replay stages and persistent public identities for earlier participants', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $event = GameEvent::factory()->create(['status' => 'settled']);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($user)->create([
        'status' => 'completed', 'rank' => 1, 'prize' => 100,
        'snapshot' => ['name' => 'Рей'],
        'result' => ['version' => 2, 'score' => -160, 'time' => 160, 'penalties' => 0, 'eliminated' => false, 'stages' => [
            ['key' => 'technical', 'decision' => 'careful', 'time' => 55, 'score' => -55, 'penalties' => 0, 'fatigue' => 16, 'focus' => 90, 'note' => 'controlled'],
        ]],
    ]);
    GameEventEntry::factory()->for($event, 'event')->create([
        'is_npc' => true, 'user_id' => null, 'pet_id' => null, 'fee' => 0,
        'status' => 'completed', 'rank' => 2, 'snapshot' => ['name' => 'Клубная собака №1'],
    ]);

    $response = $this->actingAs($user)->get(route('game-events.show', $event))
        ->assertInertia(fn (Assert $page) => $page->component('GameEventShow')
            ->where('entry.id', $entry->id)->where('entry.result.stages.0.decision', 'careful')
            ->where('entry.result.stages.0.reason', __('events.notes.controlled'))
            ->missing('event.entries.1.isNpc')->where('event.entries.1.petId', null)
            ->where('event.entries.1.name', fn (string $name): bool => $name !== '' && $name !== 'Клубная собака №1')
            ->where('event.entries.1.ownerName', fn (string $name): bool => $name !== '')
            ->where('event.entryCount', 2)->where('event.divisions.0.entryCount', 2)
            ->missing('event.seed')->missing('event.entries.0.snapshot'));
    $participant = $response->viewData('page')['props']['event']['entries'][1];
    $this->get(route('game-events.show', $event))->assertInertia(fn (Assert $page) => $page
        ->where('event.entries.1.name', $participant['name'])->where('event.entries.1.ownerName', $participant['ownerName']));
});
