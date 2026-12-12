<?php

use App\Models\CurrencyTransaction;
use App\Models\User;
use App\Modules\Onboarding\QuestCatalog;
use App\Modules\Onboarding\QuestJournal;
use Illuminate\Support\Facades\DB;

test('registration enables the journal while existing players opt in explicitly', function () {
    $journal = app(QuestJournal::class);
    $legacy = User::factory()->create();
    $chapter = array_values(QuestCatalog::chapters())[0];
    $event = array_values($chapter['steps'])[0]['event'];
    $journal->record($legacy, $event);

    expect($journal->journal($legacy)['enabled'])->toBeFalse()
        ->and($legacy->refresh()->onboarding_journal)->toBeNull();

    $journal->setHints($legacy, true);
    $journal->record($legacy, $event);
    expect($journal->journal($legacy)['completed'])->toContain(array_key_first($chapter['steps']));

    $response = $this->post(route('register.store'), [
        'name' => 'Dog Owner', 'username' => 'new_dog_owner', 'email' => 'dog-owner@example.test',
        'password' => 'test-secret', 'password_confirmation' => 'test-secret',
    ]);
    $response->assertSessionHasNoErrors();
    $newPlayer = User::query()->where('username', 'new_dog_owner')->sole();
    expect($journal->journal($newPlayer)['enabled'])->toBeTrue()
        ->and($journal->journal($newPlayer)['completed'])->toBe([]);
});

test('enrolling credits an already unlocked dog slot without another purchase', function (int $slots, bool $completed) {
    $player = User::factory()->create(['pet_slots' => $slots, 'coins' => 0]);
    $journal = app(QuestJournal::class);
    $journal->setHints($player, true);

    expect(in_array('unlock-slot', $player->fresh()->onboarding_journal['completed'], true))->toBe($completed);
    $this->assertDatabaseCount('currency_transactions', 0);
})->with([[1, false], [2, true], [9, true]]);

test('opening an existing journal repairs a skipped slot and awards the chapter only once', function () {
    $player = User::factory()->create([
        'pet_slots' => 9, 'coins' => 0,
        'onboarding_journal' => [
            ...QuestJournal::initialState(false),
            'completed' => ['inspect-market', 'inspect-achievements'],
            'skipped' => ['unlock-slot'],
        ],
    ]);

    $this->actingAs($player)->get(route('onboarding.index'))->assertOk();
    $this->get(route('onboarding.index'))->assertOk();

    $state = $player->refresh()->onboarding_journal;
    expect($state['completed'])->toContain('unlock-slot')
        ->and($state['skipped'])->toBe([])
        ->and($state['earned'])->toBe(['kennel-management'])
        ->and($state['enabled'])->toBeFalse()
        ->and($player->coins)->toBe(25)
        ->and($player->notifications()->count())->toBe(1);
    $this->assertDatabaseCount('currency_transactions', 1);
});

test('skipped steps can be resumed and hiding tips preserves a players progress', function () {
    $journal = app(QuestJournal::class);
    $user = User::factory()->create(['coins' => 0]);
    $other = User::factory()->create();
    $chapterId = array_key_first(QuestCatalog::chapters());
    $steps = QuestCatalog::chapters()[$chapterId]['steps'];
    $stepId = array_key_first($steps);
    $journal->setHints($user, true);
    $journal->select($user, $chapterId);
    foreach (array_keys($steps) as $id) {
        $journal->skip($user, $id);
    }
    $journal->skip($user, $stepId);
    expect($journal->journal($user)['skipped'])->toHaveCount(count($steps))
        ->and($journal->journal($user)['earned'])->toBe([])
        ->and($user->fresh()->coins)->toBe(0);

    $journal->resume($user, $stepId);
    $journal->setHints($user, false);
    expect($journal->journal($user)['skipped'])->not->toContain($stepId);
    $journal->record($user, $steps[$stepId]['event']);
    $journal->skip($user, $stepId);
    expect($journal->journal($user)['completed'])->toContain($stepId)
        ->and($journal->journal($user)['enabled'])->toBeFalse()
        ->and($journal->journal($user)['skipped'])->not->toContain($stepId)
        ->and($journal->journal($user)['selected'])->toBe($chapterId)
        ->and($journal->journal($other)['completed'])->toBe([]);
});

test('chapter completion awards an atomic one-time wallet entry and badge across retries', function () {
    config(['player-progress.onboarding_chapter_coins' => 37]);
    $journal = app(QuestJournal::class);
    $user = User::factory()->create(['coins' => 0]);
    $chapterId = array_key_first(QuestCatalog::chapters());
    $chapter = QuestCatalog::chapters()[$chapterId];
    $events = array_unique(array_column($chapter['steps'], 'event'));
    $finalEvent = array_pop($events);
    $journal->setHints($user, true);
    foreach ($events as $event) {
        $journal->record($user, $event);
    }
    expect($journal->journal($user)['earned'])->not->toContain($chapterId);

    expect(fn () => DB::transaction(function () use ($journal, $user, $finalEvent): void {
        $journal->record($user, $finalEvent);
        throw new RuntimeException('Interrupted gameplay transaction.');
    }))->toThrow(RuntimeException::class, 'Interrupted gameplay transaction.');
    expect($journal->journal($user)['earned'])->not->toContain($chapterId);
    $key = 'onboarding:'.$chapterId;
    $this->assertDatabaseMissing('currency_transactions', ['user_id' => $user->id, 'operation_key' => $key]);
    expect($user->notifications()->count())->toBe(0);

    $staleCopy = $user->fresh();
    $journal->record($user, $finalEvent);
    $journal->record($staleCopy, $finalEvent);
    $state = $journal->journal($user);
    $entry = CurrencyTransaction::query()->whereBelongsTo($user)->where('operation_key', $key)->sole();
    $notice = $user->notifications()->sole()->data;
    expect($notice['kind'])->toBe('onboarding_chapter')
        ->and($notice['actionUrl'])->toBe('/onboarding')
        ->and($notice['message']['en'])->toContain($chapter['badge'])
        ->and($notice['message']['ru'])->toContain('Первая дружба', '37');
    expect($state['earned'])->toContain($chapterId)
        ->and($entry->amount)->toBe($chapter['coins'])
        ->and($entry->reason)->toBe('onboarding_chapter')
        ->and($user->fresh()->coins)->toBe(array_sum(array_map(fn ($id) => QuestCatalog::chapters()[$id]['coins'], $state['earned'])));
});
