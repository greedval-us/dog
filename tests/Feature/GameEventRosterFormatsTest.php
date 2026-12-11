<?php

use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Actions\CancelGameEventEntry;
use App\Modules\Pets\Actions\RegisterGameEvent;
use App\Modules\Pets\Services\Events\GameEventRoster;
use App\Modules\Pets\Services\Events\GameEventSchedule;
use App\Modules\Pets\Services\GameEventProcessor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @param list<string> $stages */
function scheduledRosterFormat(string $discipline, string $format, array $stages, int $fieldSize = 8, string $system = 'rkf'): GameEvent
{
    return GameEvent::factory()->create([
        'discipline' => $discipline,
        'rules' => [
            'version' => 3, 'fee' => 25, 'prizes' => [100, 60, 40], 'energy_cost' => 10,
            'stages' => $stages, 'field_size' => $fieldSize, 'time_limit' => 360,
            'regulation' => [
                'version' => 2, 'system' => $system, 'rank' => $discipline === 'conformation' ? 'cac_cf' : 'qualifying',
                'format' => $format, 'country' => 'RU', 'region' => 'moscow', 'judgeId' => 'roster-judge',
            ],
        ],
    ]);
}

function openEventRoster(GameEvent $event): void
{
    DB::transaction(fn () => app(GameEventRoster::class)->initialize(GameEvent::query()->lockForUpdate()->findOrFail($event->id)));
}

function linkedRosterFinal(GameEvent $show, string $discipline): GameEvent
{
    return GameEvent::factory()->create([
        'discipline' => $discipline, 'closes_at' => $show->closes_at,
        'starts_at' => $show->ends_at->addMinutes(10), 'ends_at' => $show->ends_at->addMinutes(20),
        'rules' => [
            'version' => 3, 'field_size' => 8, 'fee' => 25, 'energy_cost' => 5, 'prizes' => [100, 60, 40],
            'stages' => ['type', 'uniformity', 'movement'], 'linked_show_id' => $show->id,
            'group_freezes_at' => $show->ends_at->utc()->toIso8601String(),
            'regulation' => [...$show->rules['regulation'], 'rank' => $discipline, 'format' => $discipline.'_ring'],
        ],
    ]);
}

function finishRosterShow(GameEvent $show, string $grade): void
{
    app(GameEventProcessor::class)->processDue($show->ends_at, limit: 1);
    expect($show->fresh()->status)->toBe('settled');
    foreach ($show->entries()->where('status', 'completed')->get() as $entry) {
        $entry->update(['result' => [...$entry->result, 'grade' => $grade]]);
    }
}

test('ten starting places admit between four and six virtual entrants', function (string $seed, int $expected) {
    Dog::factory()->create();
    $event = GameEvent::factory()->state(fn (array $attributes): array => [
        'seed' => $seed, 'rules' => [...$attributes['rules'], 'field_size' => 10],
    ])->create();

    openEventRoster($event);

    expect($event->entries()->where('is_npc', true)->where('status', 'registered')->count())->toBe($expected);
})->with(['forty percent' => ['roster-1', 4], 'fifty percent' => ['roster-2', 5], 'sixty percent' => ['roster-4', 6]]);

test('a fully displaced legacy exhibition restores related dogs when players cancel', function () {
    $this->freezeSecond();
    $breed = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true]]);
    $show = scheduledRosterFormat('conformation', 'conformation', ['type', 'structure', 'movement']);
    $player = User::factory()->create(['coins' => 1000]);
    $entries = [];
    foreach (Pet::factory()->count(4)->for($breed)->for($player)->create(['born_at' => now()->subDays(20),
        'health' => 100, 'energy' => 100, 'mood' => 100, 'hydration' => 100, 'satiety' => 100, 'cleanliness' => 100]) as $pet) {
        $entries[] = app(RegisterGameEvent::class)->handle($player, $show->id, $pet->id,
            ['stages' => array_fill(0, 3, 'balanced'), 'exhibition_class' => 'open'], [], 25, (string) Str::uuid());
    }
    $show->refresh()->update(['rules' => collect($show->rules)->except('show_family_roster')->all()]);

    app(GameEventSchedule::class)->ensureRoster($show);
    expect($show->fresh()->rules['show_family_roster']['version'])->toBe(GameEventRoster::SHOW_FAMILY_VERSION)
        ->and($show->entries()->where('is_npc', true)->exists())->toBeFalse();

    Dog::factory()->count(2)->create(['event_profile' => ['recognized_rkf' => true]]);
    app(CancelGameEventEntry::class)->handle($player, $entries[0]->id);
    app(CancelGameEventEntry::class)->handle($player, $entries[1]->id);
    [$parent, $child] = $show->entries()->where('is_npc', true)->orderBy('id')->get()->all();
    expect($parent->snapshot['age_months'])->toBeGreaterThan($child->snapshot['age_months'])
        ->and($parent->snapshot['show_family']['dog_id'])->toBe($child->snapshot['show_family']['parent_id'])
        ->and($parent->snapshot['owner_name'])->toBe($child->snapshot['owner_name'])
        ->and($parent->snapshot['breed_id'])->toBe($breed->id)
        ->and($child->snapshot['breed_id'])->toBe($breed->id)
        ->and($show->entries()->where('is_npc', false)->where('status', 'registered')->count())->toBe(2);
});

test('registered huskies share canicross category one with virtual huskies', function () {
    $this->freezeSecond();
    $breed = Dog::factory()->create(['breed' => 'siberian_husky', 'size' => 'medium']);
    $player = User::factory()->create(['coins' => 500]);
    $pet = Pet::factory()->for($breed)->for($player)->create();
    $gear = [];
    foreach (['body', 'line', 'handler'] as $slot) {
        $gear[] = InventoryItem::factory()->for($player)->create(['characteristics' => ['competition' => [
            'slot' => $slot, 'phase' => 'performance', 'disciplines' => ['canicross'],
            'sizes' => ['medium'], 'modifiers' => ['stamina' => 0.05],
            'description' => ['ru' => 'Удобная посадка', 'en' => 'Comfortable fit'],
        ]]])->id;
    }
    $event = scheduledRosterFormat('canicross', 'canicross', ['start', 'course', 'finish']);
    $plan = ['sport_class' => 'canicross_open', 'handler_category' => 'open', 'stages' => array_fill(0, 3, 'balanced')];
    openEventRoster($event);

    $entry = app(RegisterGameEvent::class)->handle($player, $event->id, $pet->id, $plan, $gear, 25, (string) Str::uuid());
    app(GameEventProcessor::class)->processDue($event->closes_at, limit: 1);

    expect($pet->fresh()->event_profile['race_category'])->toBe('1');
    expect($entry->fresh()->division)->toBe('canicross_open:1:open');
    expect($entry->fresh()->snapshot['profile']['race_category'])->toBe('1');
    $virtual = $event->entries()->where('is_npc', true)->get();
    expect($virtual)->not->toBeEmpty();
    foreach ($virtual as $runner) {
        expect($runner->division)->toBe('canicross_open:1:open');
        expect($runner->snapshot['profile']['race_category'])->toBe('1');
    }
});

test('virtual canicross runners use a size-appropriate performance kit without wearing out player items', function (string $size, string $harness, float $stamina) {
    $this->freezeSecond();
    Dog::factory()->create(['size' => $size]);
    $playerItem = InventoryItem::factory()->create(['remaining_uses' => 3]);
    $event = scheduledRosterFormat('canicross', 'canicross', ['start', 'course', 'finish']);
    openEventRoster($event);

    $this->travelTo($event->ends_at);
    app(GameEventProcessor::class)->processDue();

    $completed = $event->entries()->where('status', 'completed')->get();
    expect($completed)->toHaveCount(4);
    foreach ($completed as $entry) {
        $gear = collect($entry->snapshot['gear'])->keyBy('slot');
        expect($gear->keys()->sort()->values()->all())->toBe(['body', 'handler', 'line']);
        expect($gear->pluck('phase')->unique()->all())->toBe(['performance']);
        expect($gear->get('body')['name']['en'])->toBe($harness);
        expect($entry->snapshot['modifiers']['stamina'])->toEqualWithDelta($stamina, 0.00001);
        expect($entry->gear_ids)->toBe([]);
    }
    expect($playerItem->fresh()->remaining_uses)->toBe(3);
    $this->assertDatabaseCount('item_usages', 0);
})->with(['small runner' => ['small', 'Compact running harness', -0.01], 'large runner' => ['large', 'Running Y-harness', 0.09]]);

test('the initial show and scent test entrants complete their own judging format without human entrants', function (string $discipline, string $format, array $stages) {
    $this->freezeSecond();
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $event = scheduledRosterFormat($discipline, $format, $stages);
    openEventRoster($event);
    $entrants = $event->entries()->where('status', 'registered')->orderBy('id')->pluck('id')->all();
    expect($entrants)->toHaveCount(4);

    $processor = app(GameEventProcessor::class);
    $this->travelTo($event->closes_at);
    $processor->processDue();

    expect($event->fresh()->status)->toBe('frozen')
        ->and($event->entries()->where('status', 'frozen')->orderBy('id')->pluck('id')->all())->toBe($entrants);

    $this->travelTo($event->ends_at);
    $processor->processDue();

    expect($event->fresh()->status)->toBe('settled');
    $completed = $event->entries()->where('status', 'completed')->orderBy('id')->get();
    expect($completed->modelKeys())->toBe($entrants);
    foreach ($completed as $entry) {
        expect(array_column($entry->result['stages'], 'key'))->toBe($stages)
            ->and($entry->prize)->toBe(0);
        if ($format === 'odor_test') {
            expect($entry->rank)->toBeNull()
                ->and($entry->result['qualified'])->toBeBool();
        } else {
            expect($entry->result['grade'])->toBeString();
        }
    }
    $this->assertDatabaseCount('pets', 0);
    $this->assertDatabaseCount('pet_titles', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
})->with([
    'individual conformation' => ['conformation', 'conformation', ['type', 'structure', 'movement']],
    'individual scent recognition' => ['nosework', 'odor_test', ['odor_test']],
]);

test('a judged exhibition family competes in its physical final with its original identities and results', function (string $discipline) {
    $this->freezeSecond();
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $source = scheduledRosterFormat('conformation', 'conformation', ['type', 'structure', 'movement'], system: 'fci');
    $source->update(['seed' => 'judged-show-family']);
    $ring = linkedRosterFinal($source, $discipline);
    openEventRoster($source);
    openEventRoster($ring);
    expect($source->entries()->where('status', 'registered')->count())->toBe(4)
        ->and($ring->entries()->exists())->toBeFalse();

    $processor = app(GameEventProcessor::class);
    $processor->processDue($source->closes_at);
    expect($source->fresh()->status)->toBe('frozen')
        ->and($ring->fresh()->status)->toBe('registration');
    $processor->processDue($source->ends_at);

    expect($source->fresh()->status)->toBe('settled')
        ->and($ring->fresh()->status)->toBe('frozen');
    $individuals = $source->entries()->where('status', 'completed')->get()->keyBy('id');
    expect($individuals)->toHaveCount(4);
    foreach ($individuals as $individual) {
        expect($individual->result['grade'])->toBeIn(['excellent', 'very_good', 'good', 'satisfactory'])
            ->and(array_column($individual->result['stages'], 'key'))->toBe(['type', 'structure', 'movement']);
    }
    $group = $ring->entries()->where('status', 'frozen')->sole();
    $members = collect($group->snapshot['members']);
    expect($group->is_npc)->toBeTrue()
        ->and($group->user_id)->toBeNull()
        ->and($group->pet_id)->toBeNull()
        ->and($group->fee)->toBe(0)
        ->and($members->pluck('breed_id')->unique())->toHaveCount(1)
        ->and($members->pluck('show_entry_id')->unique())->toHaveCount($members->count());
    foreach ($members as $member) {
        $individual = $individuals->get($member['show_entry_id']);
        expect($individual)->not->toBeNull()
            ->and($member['id'])->toBeLessThan(0)
            ->and($member['id'])->toBe($individual->snapshot['show_family']['dog_id'])
            ->and($member['grade'])->toBe($individual->result['grade'])
            ->and($member['exhibition_class'])->toBe($individual->plan['exhibition_class']);
    }
    $others = $members->slice(1);
    if ($discipline === 'progeny') {
        expect($others)->toHaveCount(3)
            ->and($others->pluck('show_family.parent_id')->unique()->values()->all())->toBe([$members->first()['id']])
            ->and($members->first()['age_months'])->toBeGreaterThan($others->max('age_months') + 17)
            ->and($group->plan['offspring_ids'])->toBe($others->pluck('id')->all());
    } elseif ($discipline === 'couple') {
        expect($members)->toHaveCount(2)
            ->and($members->pluck('sex')->sort()->values()->all())->toBe(['female', 'male'])
            ->and($members->pluck('show_family.owner_id')->unique())->toHaveCount(1);
    } else {
        expect($members->count())->toBeBetween(3, 5)
            ->and($members->pluck('show_family.breeder_key')->unique())->toHaveCount(1)
            ->and($members->pluck('show_family.kennel_key')->unique())->toHaveCount(1);
    }

    $processor->processDue($ring->ends_at);
    $group->refresh();
    expect($ring->fresh()->status)->toBe('settled')
        ->and($group->status)->toBe('completed')
        ->and($group->rank)->toBe(1)
        ->and($group->result['qualified'])->toBeTrue()
        ->and($group->prize)->toBe(0)
        ->and(array_column($group->result['stages'], 'key'))->toBe(['type', 'uniformity', 'movement'])
        ->and(array_column($group->result['members'], 'id'))->toBe($members->pluck('id')->all())
        ->and($processor->processDue($ring->ends_at))->toBe(0)
        ->and($ring->entries()->sole()->id)->toBe($group->id);
    $this->assertDatabaseCount('pets', 0);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('pet_titles', 0);
    $this->assertDatabaseCount('currency_transactions', 0);

    $winner = match ($discipline) {
        'couple' => 'BEST_COUPLE', 'breeders' => 'BEST_BREEDERS_GROUP', 'progeny' => 'BEST_PROGENY_GROUP',
    };
    $this->withoutVite()->actingAs(User::factory()->create(['locale' => 'ru']))->get(route('game-events.show', $ring))
        ->assertInertia(fn (Assert $page) => $page->where('event.entryCount', 1)
            ->where('event.entries.0.name', $group->snapshot['name'])->where('event.entries.0.ownerName', $group->snapshot['owner_name'])
            ->where('event.entries.0.rank', 1)->where('event.entries.0.petId', null)->has('event.entries.0.result.members', $members->count())
            ->where('event.entries.0.awards', fn ($awards): bool => collect($awards)->firstWhere('code', $winner)['name'] === __('events.regulated_awards.'.$winner, [], 'ru'))
            ->missing('event.entries.0.result.ring_awards'));
})->with(['progeny', 'couple', 'breeders']);

test('a progeny ring cancels if an offspring lacks an admissible result from its linked exhibition', function (string $reason) {
    $this->freezeSecond();
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $source = scheduledRosterFormat('conformation', 'conformation', ['type', 'structure', 'movement']);
    $ring = linkedRosterFinal($source, 'progeny');
    openEventRoster($source);
    finishRosterShow($source, 'excellent');
    $child = $source->entries()->whereNotNull('snapshot->show_family->parent_id')->firstOrFail();

    match ($reason) {
        'low RKF grade' => $child->update(['result' => [...$child->result, 'grade' => 'good']]),
        'eliminated' => $child->update(['result' => [...$child->result, 'eliminated' => true]]),
        'absent' => $child->update(['status' => 'withdrawn', 'result' => null]),
        'missing ancestry' => $child->update(['snapshot' => collect($child->snapshot)->except('show_family')->all()]),
        'other exhibition' => $child->update(['game_event_id' => GameEvent::factory()->create([
            'discipline' => 'conformation', 'frequency' => 'weekly', 'status' => 'settled', 'rules' => $source->rules,
        ])->id]),
    };

    app(GameEventProcessor::class)->processDue($source->ends_at);
    expect($ring->fresh()->status)->toBe('cancelled')
        ->and($ring->entries()->exists())->toBeFalse();
})->with(['low RKF grade', 'eliminated', 'absent', 'missing ancestry', 'other exhibition']);

test('qualifying individual grades cannot admit a group with incompatible members', function (string $discipline, string $reason) {
    $this->freezeSecond();
    Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $source = scheduledRosterFormat('conformation', 'conformation', ['type', 'structure', 'movement']);
    $ring = linkedRosterFinal($source, $discipline);
    openEventRoster($source);
    finishRosterShow($source, 'excellent');
    $individuals = $source->entries()->orderBy('id')->get();
    expect($individuals)->toHaveCount(4);
    foreach ($individuals as $index => $individual) {
        $snapshot = $individual->snapshot;
        if ($reason === 'one unrelated offspring' && $index === 3) {
            $snapshot['show_family']['parent_id'] = null;
        } elseif ($reason === 'same sex') {
            $snapshot['sex'] = 'male';
        } elseif ($reason === 'different owners' && $snapshot['sex'] === 'female') {
            $snapshot['show_family']['owner_id'] = -1;
        } elseif (in_array($reason, ['breeder_key', 'kennel_key'], true) && $index >= 2) {
            $snapshot['show_family'][$reason] .= '-second';
        }
        $individual->update(['snapshot' => $snapshot]);
    }

    app(GameEventProcessor::class)->processDue($source->ends_at);
    expect($ring->fresh()->status)->toBe('cancelled')
        ->and($ring->entries()->exists())->toBeFalse();
})->with([
    'two direct offspring' => ['progeny', 'one unrelated offspring'],
    'same-sex pair' => ['couple', 'same sex'],
    'ownership split by sex' => ['couple', 'different owners'],
    'two dogs from each breeder' => ['breeders', 'breeder_key'],
    'two dogs from each kennel' => ['breeders', 'kennel_key'],
]);

test('the final counts admitted player pairs before offering places to judged virtual pairs', function (bool $rejectOnePair) {
    $this->freezeSecond();
    $breed = Dog::factory()->create(['event_profile' => ['recognized_rkf' => true, 'recognized_fci' => true]]);
    $source = scheduledRosterFormat('conformation', 'conformation', ['type', 'structure', 'movement'], fieldSize: 40);
    $ring = linkedRosterFinal($source, 'couple');
    openEventRoster($source);
    $register = app(RegisterGameEvent::class);
    $stages = array_fill(0, 3, 'balanced');
    $pairs = [];
    for ($number = 0; $number < 4; $number++) {
        $owner = User::factory()->create(['coins' => 1000]);
        $dogs = [];
        foreach (['male', 'female'] as $sex) {
            $dog = Pet::factory()->for($owner)->for($breed)->create(['born_at' => now()->subDays(20), 'sex' => $sex,
                'health' => 100, 'energy' => 100, 'mood' => 100, 'hydration' => 100, 'satiety' => 100, 'cleanliness' => 100]);
            $register->handle($owner, $source->id, $dog->id, ['stages' => $stages, 'exhibition_class' => 'open'], [], 25, (string) Str::uuid());
            $dogs[] = $dog;
        }
        $pairs[] = $register->handle($owner, $ring->id, $dogs[0]->id, ['stages' => $stages, 'member_ids' => [$dogs[1]->id]], [], 25, (string) Str::uuid());
    }
    finishRosterShow($source, 'excellent');
    if ($rejectOnePair) {
        $excluded = $source->entries()->where('pet_id', $pairs[3]->pet_id)->where('status', 'completed')->sole();
        $excluded->update(['result' => [...$excluded->result, 'grade' => 'good']]);
    }

    $processor = app(GameEventProcessor::class);
    $processor->processDue($source->ends_at);
    expect($ring->fresh()->status)->toBe('frozen');
    $eligiblePairs = $rejectOnePair ? array_slice($pairs, 0, 3) : $pairs;
    expect($ring->entries()->where('is_npc', false)->where('status', 'frozen')->orderBy('id')->pluck('id')->all())
        ->toBe(array_column($eligiblePairs, 'id'))
        ->and($ring->entries()->where('is_npc', true)->where('status', 'frozen')->count())->toBe($rejectOnePair ? 1 : 0);
    if ($rejectOnePair) {
        expect($pairs[3]->fresh()->status)->toBe('withdrawn')
            ->and($pairs[3]->fresh()->refunded_at)->not->toBeNull();
    }

    $processor->processDue($ring->ends_at);
    expect($ring->entries()->where('status', 'completed')->count())->toBe(4)
        ->and($ring->entries()->where('is_npc', true)->sum('prize'))->toEqual(0);
})->with(['every player pair is admitted' => false, 'one player pair misses the qualifying grade' => true]);
