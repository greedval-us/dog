<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\User;
use App\Modules\Pets\Queries\GetGameEvents;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Pagination\Cursor;

function calendarExhibition(int $startsInMinutes, string $status = 'registration', string $frequency = 'daily'): GameEvent
{
    $start = now()->addMinutes($startsInMinutes);

    return GameEvent::factory()->state(fn (array $attributes): array => [
        'discipline' => 'conformation', 'status' => $status, 'frequency' => $frequency,
        'registration_opens_at' => $start->copy()->subDay(), 'closes_at' => $start->copy()->subMinutes(15),
        'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes(10),
        'rules' => [...$attributes['rules'], 'version' => 3, 'regulation' => ['system' => 'rkf', 'format' => 'conformation']],
    ])->create();
}

function calendarFinal(GameEvent $parent, string $discipline, int $minutesAfterShow, string $status = 'registration'): GameEvent
{
    $start = $parent->ends_at->addMinutes($minutesAfterShow);

    return GameEvent::factory()->create([
        'discipline' => $discipline, 'frequency' => $parent->frequency, 'status' => $status,
        'registration_opens_at' => $parent->registration_opens_at, 'closes_at' => $parent->closes_at,
        'starts_at' => $start, 'ends_at' => $start->addMinutes(10),
        'rules' => [...$parent->rules, 'linked_show_id' => $parent->id,
            'regulation' => ['system' => 'rkf', 'format' => $discipline.'_ring']],
    ]);
}

test('calendar pages count exhibitions once and keep sorted finals with the correct show on either side of the cursor', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    GameEvent::factory()->count(29)->sequence(fn (Sequence $row): array => [
        'starts_at' => now()->addMinutes(60 + $row->index), 'ends_at' => now()->addMinutes(90 + $row->index),
    ])->create();
    $firstShow = calendarExhibition(90);
    $secondShow = calendarExhibition(120, frequency: 'monthly');
    $breeders = calendarFinal($firstShow, 'breeders', 40);
    $couple = calendarFinal($firstShow, 'couple', 25);
    $progeny = calendarFinal($firstShow, 'progeny', 10);
    $otherCouple = calendarFinal($secondShow, 'couple', 50);
    $documentary = GameEvent::factory()->create(['discipline' => 'progeny', 'starts_at' => now()->addMinutes(200),
        'ends_at' => now()->addMinutes(220)]);
    $calendar = app(GetGameEvents::class);

    $first = $calendar->index($player);
    expect($first['events'])->toHaveCount(30)
        ->and($first['events'][29]['id'])->toBe($firstShow->id)
        ->and(array_column($first['events'][29]['finals'], 'id'))->toBe([$progeny->id, $couple->id, $breeders->id])
        ->and(array_column($first['openEventPreviews'], 'id'))->toBe([$documentary->id]);
    $second = $calendar->index($player, [], Cursor::fromEncoded($first['nextCursor']));
    expect(array_column($second['events'], 'id'))->toBe([$secondShow->id, $documentary->id])
        ->and(array_column($second['events'][0]['finals'], 'id'))->toBe([$otherCouple->id])
        ->and($second['events'][1]['finals'] ?? [])->toBe([])
        ->and($second['nextCursor'])->toBeNull();

    $monthly = $calendar->index($player, ['kind' => 'exhibition', 'frequency' => 'monthly']);
    expect(array_column($monthly['events'], 'id'))->toBe([$secondShow->id])
        ->and(array_column($monthly['events'][0]['finals'], 'id'))->toBe([$otherCouple->id]);
    $competition = $calendar->index($player, ['kind' => 'competition']);
    expect($competition['events'])->toHaveCount(29)
        ->and(array_unique(array_column($competition['events'], 'discipline')))->toBe(['agility']);
});

test('a finished exhibition stays in the public calendar while its final is running', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    $parent = calendarExhibition(-60, 'settled');
    $finished = calendarFinal($parent, 'progeny', 10, 'settled');
    $cancelled = calendarFinal($parent, 'breeders', 25, 'cancelled');
    $active = calendarFinal($parent, 'couple', 45, 'frozen');
    $calendar = app(GetGameEvents::class);

    $events = $calendar->index($player)['events'];
    expect(array_column($events, 'id'))->toBe([$parent->id])
        ->and($events[0]['status'])->toBe('completed')
        ->and(array_column($events[0]['finals'], 'status', 'id'))->toBe([
            $finished->id => 'completed', $cancelled->id => 'cancelled', $active->id => 'locked',
        ]);
    $this->travelTo($active->ends_at->addMinute());
    $active->update(['status' => 'settled']);
    expect($calendar->index($player)['events'])->toBe([]);
});

test('a malformed exhibition link leaves its event visible as an independent start', function (string $defect) {
    $this->freezeSecond();
    $player = User::factory()->create();
    $show = calendarExhibition(100);
    $ring = calendarFinal($show, 'progeny', 20);
    match ($defect) {
        'untyped source' => $ring->update(['rules' => [...$ring->rules, 'linked_show_id' => (string) $show->id]]),
        'different deadline' => $ring->update(['closes_at' => $show->closes_at->addMinute()]),
        'different format' => $ring->update(['rules' => [...$ring->rules, 'regulation' => ['format' => 'breeders_ring']]]),
    };

    $events = app(GetGameEvents::class)->index($player, ['kind' => 'exhibition'])['events'];
    expect(array_column($events, 'id'))->toBe([$show->id, $ring->id])
        ->and($events[0]['finals'])->toBe([]);
})->with(['untyped source', 'different deadline', 'different format']);

test('an upcoming exhibition beyond the first page brings its own finals into the discipline preview', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    GameEvent::factory()->count(30)->sequence(fn (Sequence $row): array => [
        'starts_at' => now()->addMinutes(60 + $row->index), 'ends_at' => now()->addMinutes(90 + $row->index),
    ])->create();
    $show = calendarExhibition(200);
    $ring = calendarFinal($show, 'couple', 10);
    $calendar = app(GetGameEvents::class);

    $first = $calendar->index($player);
    expect(array_column($first['events'], 'discipline'))->each->toBe('agility');
    expect(array_column($first['openEventPreviews'], 'id'))->toBe([$show->id])
        ->and(array_column($first['openEventPreviews'][0]['finals'], 'id'))->toBe([$ring->id]);
    $next = $calendar->index($player, [], Cursor::fromEncoded($first['nextCursor']));
    expect(array_column($next['events'], 'id'))->toBe([$show->id])
        ->and(array_column($next['events'][0]['finals'], 'id'))->toBe([$ring->id]);
});

test('my entries follows active final entries without marking an unentered individual show', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    $parent = calendarExhibition(60);
    $ownFinal = calendarFinal($parent, 'couple', 10);
    $otherFinal = calendarFinal($parent, 'breeders', 30);
    GameEventEntry::factory()->for($ownFinal, 'event')->for($player)->create();
    GameEventEntry::factory()->for($otherFinal, 'event')->create();
    $unrelated = calendarExhibition(160);
    $otherEntry = calendarFinal($unrelated, 'progeny', 10);
    GameEventEntry::factory()->for($otherEntry, 'event')->create();
    GameEventEntry::factory()->for($otherEntry, 'event')->for($player)->create(['status' => 'cancelled']);
    $calendar = app(GetGameEvents::class);
    $filters = ['kind' => 'exhibition', 'mine' => true];

    $this->actingAs($player)->withHeaders([
        'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'GameEvents', 'X-Inertia-Partial-Data' => 'events',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
    ])->get(route('game-events.index', $filters))->assertJsonCount(1, 'props.events')
        ->assertJsonPath('props.events.0.id', $parent->id)->assertJsonPath('props.events.0.hasOwnEntry', false)
        ->assertJsonPath('props.events.0.finals.0.id', $ownFinal->id)->assertJsonPath('props.events.0.finals.0.hasOwnEntry', true)
        ->assertJsonPath('props.events.0.finals.0.teams', [])
        ->assertJsonPath('props.events.0.finals.1.id', $otherFinal->id)->assertJsonPath('props.events.0.finals.1.hasOwnEntry', false);
    $ownFinal->entries()->where('user_id', $player->id)->update(['status' => 'withdrawn']);
    expect($calendar->index($player, $filters)['events'])->toBe([]);
});

test('the calendar keeps recent completed final entries in the players history for seven days', function () {
    $this->freezeSecond();
    $player = User::factory()->create();
    $show = calendarExhibition(-120, 'settled');
    $final = calendarFinal($show, 'couple', 10, 'settled');
    GameEventEntry::factory()->for($final, 'event')->for($player)->create(['status' => 'completed']);
    $calendar = app(GetGameEvents::class);

    expect(array_column($calendar->index($player, ['mine' => true])['events'], 'id'))->toBe([$show->id])
        ->and($calendar->index(User::factory()->create())['events'])->toBe([]);
    $this->travel(8)->days();
    expect($calendar->index($player, ['mine' => true])['events'])->toBe([]);
});

test('calendar finals publish only confirmed team names with the same fields for players and virtual entrants', function () {
    $this->freezeSecond();
    $viewer = User::factory()->create();
    $show = calendarExhibition(-15, 'settled');
    $ring = calendarFinal($show, 'couple', 10, 'frozen');
    $pending = calendarFinal($show, 'breeders', 30);
    $owner = User::factory()->create(['username' => 'CedarKennel']);
    $frozen = GameEventEntry::factory()->for($ring, 'event')->for($owner)->create(['status' => 'frozen',
        'snapshot' => ['name' => 'Unused anchor', 'members' => [['name' => 'Alba'], ['name' => 'Flint']]]]);
    $virtual = GameEventEntry::factory()->for($ring, 'event')->create([
        'status' => 'completed', 'is_npc' => true, 'user_id' => null, 'pet_id' => null, 'fee' => 0,
        'result' => ['members' => []],
        'snapshot' => ['owner_name' => 'SilverVale', 'members' => [['id' => -1, 'name' => 'Mika'], ['id' => -2, 'name' => 'Echo']]],
    ]);
    $archived = GameEventEntry::factory()->for($ring, 'event')->for($owner)->create([
        'status' => 'completed', 'snapshot' => ['members' => []],
        'result' => ['members' => [['name' => 'Runa'], ['name' => 'Orion']]],
    ]);
    foreach (['registered', 'withdrawn', 'cancelled'] as $excluded) {
        GameEventEntry::factory()->for($ring, 'event')->create(['status' => $excluded,
            'snapshot' => ['members' => [['name' => 'Excluded team']]]]);
    }
    GameEventEntry::factory()->for($pending, 'event')->create(['status' => 'registered',
        'snapshot' => ['members' => [['name' => 'Pending team']]]]);

    $events = app(GetGameEvents::class)->index($viewer)['events'];
    $finals = collect($events)->sole('id', $show->id)['finals'];
    $public = collect($finals)->sole('id', $ring->id);
    expect($public['discipline'])->toBe('couple')
        ->and($public['startsAt'])->toBe($ring->starts_at->toIso8601String())
        ->and($public['status'])->toBe('locked')
        ->and($public['hasOwnEntry'])->toBeFalse();
    $teams = collect($public['teams'])->keyBy('id');
    expect($teams->count())->toBe(3)
        ->and($teams[$frozen->id])->toEqual(['id' => $frozen->id, 'ownerName' => 'CedarKennel', 'members' => ['Alba', 'Flint']])
        ->and($teams[$archived->id]['members'])->toBe(['Runa', 'Orion'])
        ->and($teams[$virtual->id])->toEqual(['id' => $virtual->id, 'ownerName' => 'SilverVale', 'members' => ['Mika', 'Echo']]);
    expect(collect($finals)->sole('id', $pending->id)['teams'])->toBe([]);
});
