<?php

use App\Models\Achievement;
use App\Models\BreedingLitter;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\ItemPurchase;
use App\Models\Pet;
use App\Models\PetTitle;
use App\Models\PlayerAchievement;
use App\Models\Puppy;
use App\Models\PuppyPlacement;
use App\Models\ShopOffer;
use App\Models\User;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Queries\GetPlayerGameStatistics;
use App\Modules\Players\Services\PlayerProgress;
use Database\Seeders\AchievementSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->freezeSecond();
});

function recordedPlayerEvent(User $owner, Pet $pet, string $discipline, string $frequency, int $rank, int $fee, int $prize, bool $eliminated = false): GameEventEntry
{
    $startsAt = now()->addHours(2)->addMinutes(GameEvent::query()->count());
    $event = GameEvent::factory()->create([
        'discipline' => $discipline, 'frequency' => $frequency, 'status' => 'settled',
        'starts_at' => $startsAt, 'closes_at' => $startsAt->subMinutes(15), 'ends_at' => $startsAt->addMinutes(10),
    ]);

    return GameEventEntry::factory()->for($owner)->for($pet)->for($event, 'event')->create([
        'status' => 'completed', 'completed_at' => now()->subDay(), 'rank' => $rank,
        'fee' => $fee, 'prize' => $prize, 'result' => ['eliminated' => $eliminated], 'experience_awarded' => 20,
    ]);
}

function recordedPlayerTitle(GameEventEntry $entry): PetTitle
{
    return PetTitle::factory()->create([
        'pet_id' => $entry->pet_id, 'game_event_entry_id' => $entry->id,
        'discipline' => $entry->event->discipline, 'frequency' => $entry->event->frequency,
    ]);
}

test('batched event progress locks saved results and awards a retried or repeated entry only once', function () {
    $player = User::factory()->create(['experience' => '50']);
    $pet = Pet::factory()->for($player)->create();
    $first = recordedPlayerEvent($player, $pet, 'agility', 'daily', 1, 0, 0);
    $second = recordedPlayerEvent($player, $pet, 'agility', 'weekly', 2, 0, 0);
    GameEventEntry::query()->whereKey([$first->id, $second->id])->update(['experience_awarded' => null]);
    $first->rank = 2;
    $facts = static fn (GameEventEntry $entry): PlayerProgressFact => new PlayerProgressFact(
        'competition', $entry->completed_at, competitionWin: $entry->rank === 1,
    );

    $progress = app(PlayerProgress::class);
    $progress->awardEventEntries([$second, $first, $second], $facts);
    $progress->awardEventEntries([$first, $second], $facts);

    expect($player->refresh()->experience)->toBe('90')
        ->and($player->competition_wins)->toBe(1)
        ->and($player->pet_statistics['competition'])->toBe(2)
        ->and($first->fresh()->rank)->toBe(1);
});

test('a batch reads achievements and event history once and keeps individual win totals', function () {
    $winner = Achievement::factory()->create(['rules' => ['metric' => 'competition_wins', 'target' => 2]]);
    $players = User::factory()->count(3)->create();
    $entries = [];
    foreach ($players as $index => $player) {
        $pet = Pet::factory()->for($player)->create();
        $entries[] = recordedPlayerEvent($player, $pet, 'agility', 'daily', $index + 1, 0, 0);
    }
    $players[0]->forceFill(['competition_wins' => 1])->save();
    GameEventEntry::query()->whereKey(array_column($entries, 'id'))->update(['experience_awarded' => null]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        app(PlayerProgress::class)->awardEventEntries($entries, static fn (GameEventEntry $entry): PlayerProgressFact => new PlayerProgressFact(
            'competition', $entry->completed_at, competitionWin: $entry->rank === 1,
        ));
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "achievements"')))->toHaveCount(1);
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "game_event_entries" as "entries"')))->toHaveCount(1);
    $this->assertDatabaseHas('player_achievements', ['achievement_id' => $winner->id, 'user_id' => $players[0]->id, 'progress' => 2]);
    $this->assertDatabaseCount('player_achievements', 1);
    expect($players[0]->notifications()->count())->toBe(1);
});

test('multiple entries for one player reuse event history and refresh achievement unlocks', function (string $code, string $discipline, int $historyReads, int $notices) {
    Achievement::factory()->create(['rules' => ['metric' => 'agility_wins', 'target' => 1]]);
    Achievement::factory()->create(['rules' => ['metric' => 'competition_starts', 'target' => 5]]);
    $player = User::factory()->create();
    $pet = Pet::factory()->for($player)->create();
    $entries = [
        recordedPlayerEvent($player, $pet, $discipline, 'daily', 1, 0, 0),
        recordedPlayerEvent($player, $pet, $discipline, 'weekly', 2, 0, 0),
    ];
    GameEventEntry::query()->whereKey(array_column($entries, 'id'))->update(['experience_awarded' => null]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        app(PlayerProgress::class)->awardEventEntries($entries, static fn (GameEventEntry $entry): PlayerProgressFact => new PlayerProgressFact(
            $code, $entry->completed_at, competitionWin: $code === 'competition' && $entry->rank === 1,
            exhibitionWin: $code === 'exhibition' && $entry->rank === 1,
        ));
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "game_event_entries" as "entries"')))->toHaveCount($historyReads);
    expect($player->notifications()->count())->toBe($notices);
    expect($player->refresh()->pet_statistics[$code])->toBe(2);
})->with([
    'one shared competition query' => ['competition', 'agility', 1, 1],
    'no sport metrics in a show' => ['exhibition', 'conformation', 0, 0],
]);

test('public statistics aggregate saved human event receipts without losing history after a dog changes owners', function () {
    $owner = User::factory()->create(['coins' => 317, 'experience' => '90']);
    $viewer = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    $agility = recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 100);
    recordedPlayerEvent($owner, $pet, 'nosework', 'weekly', 2, 100, 300);
    $canicross = recordedPlayerEvent($owner, $pet, 'canicross', 'monthly', 1, 300, 2000);
    recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 777, true);
    $conformation = recordedPlayerEvent($owner, $pet, 'conformation', 'weekly', 1, 100, 500);
    recordedPlayerEvent($owner, $pet, 'progeny', 'monthly', 3, 300, 600);
    foreach ([$agility, $canicross, $conformation] as $entry) {
        recordedPlayerTitle($entry);
    }
    foreach (['registered', 'frozen', 'cancelled', 'withdrawn'] as $status) {
        recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 5000)->update(['status' => $status]);
    }
    GameEventEntry::factory()->for($agility->event, 'event')->create([
        'is_npc' => true, 'user_id' => null, 'pet_id' => null, 'status' => 'completed',
        'completed_at' => now(), 'rank' => 1, 'result' => ['eliminated' => false], 'fee' => 0, 'prize' => 0,
    ]);
    recordedPlayerEvent($viewer, $pet, 'nosework', 'daily', 1, 25, 100);
    $pet->update(['user_id' => $viewer->id]);

    $this->actingAs($viewer)->get(route('players.show', $owner->username))->assertInertia(fn (Assert $page) => $page
        ->where('player.dogsCount', 0)->where('player.competitionWins', 2)->where('player.exhibitionWins', 1)
        ->where('player.statistics.competitionStarts', 4)->where('player.statistics.competitionPodiums', 3)
        ->where('player.statistics.competitionWins', 2)->where('player.statistics.exhibitionStarts', 2)
        ->where('player.statistics.exhibitionPodiums', 2)->where('player.statistics.exhibitionWins', 1)
        ->where('player.statistics.agilityWins', 1)->where('player.statistics.noseworkWins', 0)
        ->where('player.statistics.canicrossWins', 1)->where('player.statistics.conformationWins', 1)
        ->where('player.statistics.progenyStarts', 1)->where('player.statistics.progenyWins', 0)
        ->where('player.statistics.weeklyEventWins', 1)->where('player.statistics.monthlyEventWins', 1)
        ->where('player.statistics.titlesCount', 3)->where('player.statistics.titledDogsCount', 1)
        ->where('player.statistics.eventPrizeCoins', 3500)->where('player.statistics.eventFeesCoins', 850));

    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 317, 'experience' => '90', 'competition_wins' => 0]);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('only championships and legacy wins count as titles even when a win has multiple award records', function () {
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    $winner = recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 100);
    foreach (['AGILITY_START' => 'qualification', 'PLACE_1' => 'placement', 'CACAg' => 'certificate'] as $code => $kind) {
        PetTitle::factory()->create(['pet_id' => $pet->id, 'game_event_entry_id' => $winner->id, 'code' => $code, 'kind' => $kind]);
    }
    $litter = BreedingLitter::factory()->create(['initiator_id' => $owner->id, 'delivered_at' => now()]);
    Puppy::factory()->for($litter, 'litter')->create(['pet_id' => $pet->id, 'status' => 'placed']);
    $another = Pet::factory()->for($owner)->create();
    $runnerUp = recordedPlayerEvent($owner, $another, 'agility', 'weekly', 2, 100, 300);
    Puppy::factory()->for($litter, 'litter')->create(['pet_id' => $another->id, 'status' => 'placed']);
    PetTitle::factory()->create(['pet_id' => $another->id, 'game_event_entry_id' => $runnerUp->id, 'code' => 'SPORT_NATIONAL_CH', 'kind' => 'championship']);

    $statistics = app(GetPlayerGameStatistics::class)->handle($owner);

    expect($statistics->titlesCount)->toBe(1);
    expect($statistics->titledDogsCount)->toBe(1);
    expect($statistics->titledOffspring)->toBe(1);
    expect($statistics->achievementMetrics()['titled_offspring'])->toBe(0);
});

test('collective group wins remain separate statistics and count once in exhibition totals for the entry owner', function () {
    $owner = User::factory()->create(['coins' => 317]);
    $otherOwner = User::factory()->create();
    $anchor = Pet::factory()->for($owner)->create();
    recordedPlayerEvent($owner, $anchor, 'couple', 'daily', 1, 20, 80);
    recordedPlayerEvent($owner, $anchor, 'breeders', 'weekly', 1, 30, 120);
    recordedPlayerEvent($owner, $anchor, 'couple', 'daily', 2, 20, 40);
    recordedPlayerEvent($otherOwner, $anchor, 'breeders', 'daily', 1, 30, 120);

    $statistics = app(GetPlayerGameStatistics::class)->handle($owner);

    expect($statistics->coupleWins)->toBe(1);
    expect($statistics->breedersWins)->toBe(1);
    expect($statistics->exhibitionStarts)->toBe(3);
    expect($statistics->exhibitionPodiums)->toBe(3);
    expect($statistics->exhibitionWins)->toBe(2);
    expect($statistics->competitionStarts)->toBe(0);
    expect($statistics->competitionWins)->toBe(0);
    expect($statistics->conformationWins)->toBe(0);
    expect($statistics->progenyStarts)->toBe(0);
    expect($statistics->eventPrizeCoins)->toBe(240);
    expect($statistics->eventFeesCoins)->toBe(70);
    expect($statistics->achievementMetrics()['exhibition_wins'])->toBe(2);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 317]);
    $this->assertDatabaseCount('currency_transactions', 0);
});

test('incomplete malformed and eliminated receipts never become wins podiums or titles', function () {
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    $valid = recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 100);
    $invalid = [
        ['result' => null], ['result' => []], ['rank' => null], ['completed_at' => null],
        ['result' => ['eliminated' => true]],
        ['result' => ['eliminated' => 'false']],
    ];
    foreach ($invalid as $attributes) {
        $entry = recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 999);
        $entry->update($attributes);
        recordedPlayerTitle($entry);
    }
    recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 999)->event->update(['status' => 'cancelled']);

    $statistics = app(GetPlayerGameStatistics::class)->handle($owner);

    expect($statistics->competitionStarts)->toBe(4);
    expect($statistics->competitionPodiums)->toBe(1);
    expect($statistics->competitionWins)->toBe(1);
    expect($statistics->titlesCount)->toBe(0);
    expect($statistics->eventPrizeCoins)->toBe(100);
    expect($statistics->eventFeesCoins)->toBe(100);
});

test('unplaced regulated starts require a completed protocol and cannot contribute prize money', function () {
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    $results = [
        ['version' => 3, 'eliminated' => false, 'qualified' => false],
        ['version' => 3, 'eliminated' => false],
        ['version' => 3, 'eliminated' => 'false', 'qualified' => false],
    ];
    foreach ($results as $result) {
        $entry = recordedPlayerEvent($owner, $pet, 'conformation', 'weekly', 1, 100, 500);
        $entry->event->update(['rules' => [...$entry->event->rules, 'version' => 3]]);
        $entry->update(['rank' => null, 'result' => $result]);
    }

    $statistics = app(GetPlayerGameStatistics::class)->handle($owner);

    expect($statistics->exhibitionStarts)->toBe(1);
    expect($statistics->eventFeesCoins)->toBe(100);
    expect($statistics->eventPrizeCoins)->toBe(0);
});

test('breeding and puppy trade statistics follow initiator and placement receipts across later handoffs', function () {
    $owner = User::factory()->create();
    $buyer = User::factory()->create();
    $parent = Pet::factory()->for($owner)->create();
    $first = BreedingLitter::factory()->for($parent, 'ownPet')->create(['initiator_id' => $owner->id, 'delivered_at' => now()->subDays(2)]);
    $second = BreedingLitter::factory()->for($parent, 'ownPet')->create(['initiator_id' => $owner->id, 'delivered_at' => now()->subDay()]);
    $pending = BreedingLitter::factory()->for($parent, 'ownPet')->create(['initiator_id' => $owner->id]);
    $foreign = BreedingLitter::factory()->for($parent, 'ownPet')->create(['initiator_id' => $buyer->id, 'delivered_at' => now()]);
    $descendant = Pet::factory()->for($buyer)->create();
    $kept = Puppy::factory()->for($first, 'litter')->create(['user_id' => $owner->id, 'status' => 'placed']);
    $sold = Puppy::factory()->for($second, 'litter')->create(['user_id' => $buyer->id, 'status' => 'placed', 'pet_id' => $descendant->id]);
    Puppy::factory()->for($pending, 'litter')->create(['user_id' => $owner->id, 'status' => 'unborn']);
    $purchased = Puppy::factory()->for($foreign, 'litter')->create(['user_id' => $owner->id, 'status' => 'placed']);
    PuppyPlacement::factory()->for($kept)->for($owner)->create(['kind' => 'keep']);
    PuppyPlacement::factory()->for($sold)->for($buyer)->create(['kind' => 'purchase', 'seller_id' => $owner->id, 'price' => 120]);
    PuppyPlacement::factory()->for($purchased)->for($owner)->create(['kind' => 'purchase', 'seller_id' => $buyer->id, 'price' => 90]);
    $win = recordedPlayerEvent($buyer, $descendant, 'conformation', 'weekly', 1, 100, 500);
    recordedPlayerTitle($win);
    recordedPlayerTitle(recordedPlayerEvent($buyer, $descendant, 'nosework', 'monthly', 1, 300, 2000));
    $parent->update(['user_id' => $buyer->id]);

    $statistics = app(GetPlayerGameStatistics::class)->handle($owner);

    expect($statistics->littersStarted)->toBe(3);
    expect($statistics->littersBorn)->toBe(2);
    expect($statistics->puppiesBorn)->toBe(2);
    expect($statistics->puppiesKept)->toBe(1);
    expect($statistics->puppiesPurchased)->toBe(1);
    expect($statistics->puppiesSold)->toBe(1);
    expect($statistics->puppySalesCoins)->toBe(120);
    expect($statistics->titledOffspring)->toBe(1);
    expect($statistics->achievementMetrics()['titled_offspring'])->toBe(1);
    expect($statistics->titlesCount)->toBe(0);
});

test('ammunition purchase statistics use the durable item snapshot rather than the current catalogue or inventory', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $offer = ShopOffer::factory()->create();
    $snapshot = $offer->item->inventorySnapshot();
    $snapshot['characteristics']['competition'] = ['slot' => 'body', 'disciplines' => ['agility']];
    ItemPurchase::factory()->count(3)->for($owner)->for($offer, 'offer')->create(['item_snapshot' => $snapshot]);
    ItemPurchase::factory()->for($other)->for($offer, 'offer')->create(['item_snapshot' => $snapshot]);
    foreach ([null, 'body'] as $invalid) {
        ItemPurchase::factory()->for($owner)->for($offer, 'offer')->create([
            'item_snapshot' => ['characteristics' => ['competition' => $invalid]],
        ]);
    }
    ItemPurchase::factory()->for($owner)->for($offer, 'offer')->create(['item_snapshot' => ['characteristics' => []]]);
    $offer->item->update(['characteristics' => ['competition' => ['slot' => 'body']]]);

    expect(app(GetPlayerGameStatistics::class)->handle($owner)->ammunitionPurchases)->toBe(3);

    $this->assertDatabaseCount('inventory_items', 0);
});

test('historical results unlock the new achievement cards on viewing without replaying rewards', function () {
    $this->seed(AchievementSeeder::class);
    $owner = User::factory()->create(['coins' => 317, 'gems' => 9, 'experience' => '90']);
    $pet = Pet::factory()->for($owner)->create();
    recordedPlayerEvent($owner, $pet, 'agility', 'daily', 1, 25, 100)->update(['experience_awarded' => null]);
    recordedPlayerEvent($owner, $pet, 'nosework', 'weekly', 1, 100, 500);
    recordedPlayerEvent($owner, $pet, 'canicross', 'monthly', 1, 300, 2000);
    recordedPlayerEvent($owner, $pet, 'conformation', 'daily', 1, 25, 100);
    recordedPlayerEvent($owner, $pet, 'progeny', 'daily', 3, 25, 40);
    $experienceByEntry = static fn (): array => GameEventEntry::query()->where('user_id', $owner->id)
        ->orderBy('id')->pluck('experience_awarded', 'id')->all();
    $savedExperience = $experienceByEntry();

    $this->actingAs($owner)->get(route('players.achievements', $owner->username))->assertInertia(fn (Assert $page) => $page->has('achievements', 35));
    $unlocked = PlayerAchievement::query()->where('user_id', $owner->id)->whereNotNull('unlocked_at')
        ->join('achievements', 'achievements.id', '=', 'player_achievements.achievement_id')->pluck('code')->all();

    expect($unlocked)->toContain('first-competition', 'first-competition-podium', 'competition-winner',
        'agility-winner', 'nosework-winner', 'canicross-winner', 'first-exhibition', 'first-exhibition-podium',
        'exhibition-winner', 'weekly-champion', 'monthly-champion', 'first-progeny-show');
    $starts = Achievement::query()->where('code', 'competition-20')->sole();
    $this->assertDatabaseHas('player_achievements', ['user_id' => $owner->id, 'achievement_id' => $starts->id, 'progress' => 3, 'unlocked_at' => null]);
    $savedUnlocks = PlayerAchievement::query()->where('user_id', $owner->id)->pluck('unlocked_at', 'achievement_id')->all();
    $this->travel(1)->days();
    $this->get(route('players.achievements', $owner->username))->assertOk();
    expect(PlayerAchievement::query()->where('user_id', $owner->id)->pluck('unlocked_at', 'achievement_id')->all())->toEqual($savedUnlocks);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 317, 'gems' => 9, 'experience' => '90']);
    $this->assertDatabaseCount('currency_transactions', 0);
    expect($experienceByEntry())->toBe($savedExperience);
});

test('twenty completed competitions unlock the lifetime start target and exclude unfinished registrations', function () {
    $this->seed(AchievementSeeder::class);
    $owner = User::factory()->create();
    $pet = Pet::factory()->for($owner)->create();
    for ($index = 0; $index < 19; $index++) {
        recordedPlayerEvent($owner, $pet, 'agility', 'daily', 4, 25, 0);
    }
    $last = recordedPlayerEvent($owner, $pet, 'agility', 'daily', 4, 25, 0);
    $last->update(['status' => 'frozen', 'completed_at' => null]);
    app(PlayerProgress::class)->refreshAchievements($owner);
    $achievement = Achievement::query()->where('code', 'competition-20')->sole();
    $this->assertDatabaseHas('player_achievements', ['user_id' => $owner->id, 'achievement_id' => $achievement->id, 'progress' => 19, 'unlocked_at' => null]);
    $last->update(['status' => 'completed', 'completed_at' => now()]);

    app(PlayerProgress::class)->refreshAchievements($owner);

    $state = PlayerAchievement::query()->where('user_id', $owner->id)->where('achievement_id', $achievement->id)->sole();
    expect($state->progress)->toBe(20);
    expect($state->unlocked_at)->not->toBeNull();
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'experience' => '0']);
});

test('litter and puppy achievements use delivered births and unlock at five litters and ten puppies', function () {
    $this->seed(AchievementSeeder::class);
    $owner = User::factory()->create();
    $parent = Pet::factory()->for($owner)->create();
    for ($index = 0; $index < 5; $index++) {
        $litter = BreedingLitter::factory()->for($parent, 'ownPet')->create([
            'initiator_id' => $owner->id, 'born_at' => now()->subDay(), 'delivered_at' => $index < 4 ? now() : null,
        ]);
        Puppy::factory()->count(2)->for($litter, 'litter')->create(['status' => $index < 4 ? 'pending' : 'unborn']);
    }
    app(PlayerProgress::class)->refreshAchievements($owner);
    $litters = Achievement::query()->where('code', 'breeder-5')->sole();
    $puppies = Achievement::query()->where('code', 'puppies-10')->sole();
    $this->assertDatabaseHas('player_achievements', ['user_id' => $owner->id, 'achievement_id' => $litters->id, 'progress' => 4, 'unlocked_at' => null]);
    $this->assertDatabaseHas('player_achievements', ['user_id' => $owner->id, 'achievement_id' => $puppies->id, 'progress' => 8, 'unlocked_at' => null]);
    $litter->update(['delivered_at' => now()]);

    app(PlayerProgress::class)->refreshAchievements($owner);

    expect(PlayerAchievement::query()->where('user_id', $owner->id)->where('achievement_id', $litters->id)->sole()->unlocked_at)->not->toBeNull();
    expect(PlayerAchievement::query()->where('user_id', $owner->id)->where('achievement_id', $puppies->id)->sole()->unlocked_at)->not->toBeNull();
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'experience' => '0']);
});

test('bounded historical metrics read only their relevant receipts', function () {
    $owner = User::factory()->create();
    BreedingLitter::factory()->create(['initiator_id' => $owner->id, 'delivered_at' => now()]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $statistics = app(GetPlayerGameStatistics::class)->handle($owner, [AchievementMetric::LittersBorn]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($statistics->littersBorn)->toBe(1);
    expect($queries)->toHaveCount(1);
    expect($queries[0]['query'])->toContain('breeding_litters')->not->toContain('game_event_entries', 'item_purchases', 'puppy_placements');
});
