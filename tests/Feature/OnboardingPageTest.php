<?php

use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Onboarding\QuestJournal;
use Inertia\Testing\AssertableInertia as Assert;

test('the quest journal belongs to the signed-in player and older players may opt in', function () {
    $this->get('/onboarding')->assertRedirect(route('login'));
    $player = User::factory()->create(['locale' => 'en']);
    $this->actingAs($player)->get('/onboarding')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Onboarding')
        ->where('journal.enabled', false)
        ->where('journal.chapters.0.id', 'first-friend')
        ->where('journal.chapters.0.steps.0.id', 'visit-kennel'));

    $this->from('/onboarding')->patch('/onboarding/hints', ['enabled' => true])->assertRedirect('/onboarding');
    $this->post('/onboarding/steps/visit-kennel/skip')->assertRedirect();
    $this->get('/onboarding')->assertInertia(fn (Assert $page) => $page
        ->where('journal.enabled', true)
        ->where('journal.chapters.0.steps.0.status', 'skipped')
        ->where('journal.chapters.0.earned', false));
    $this->post('/onboarding/steps/visit-kennel/resume')->assertRedirect();
    $this->post('/onboarding/chapters/first-friend/select')->assertRedirect();
    $this->get('/onboarding')->assertInertia(fn (Assert $page) => $page
        ->where('journal.selected', 'first-friend')
        ->where('journal.chapters.0.steps.0.status', 'pending'));
    $this->post('/onboarding/steps/missing-step/skip')->assertSessionHasErrors('step');
    $this->post('/onboarding/chapters/missing-chapter/select')->assertSessionHasErrors('chapter');
    $this->patch('/onboarding/hints', ['enabled' => 'perhaps'])->assertSessionHasErrors('enabled');

    $this->actingAs(User::factory()->create())->get('/onboarding')->assertInertia(fn (Assert $page) => $page
        ->where('journal.enabled', false)
        ->where('journal.selected', null));
});

test('a new player gets a contextual first step and only an interactive kennel visit counts', function () {
    $this->post(route('register'), [
        'name' => 'Quest Player', 'username' => 'quest_player', 'email' => 'quest@example.test',
        'password' => 'Quest-Password-29', 'password_confirmation' => 'Quest-Password-29',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('onboarding.hint.stepId', 'visit-kennel')
        ->where('onboarding.hint.url', '/kennel'));
    $this->get('/dashboard?quest=learn-skill')->assertInertia(fn (Assert $page) => $page
        ->where('onboarding.hint.stepId', 'learn-skill')
        ->where('onboarding.hint.url', '/kennel')
        ->where('onboarding.hint.hint', fn ($hint) => str_starts_with($hint, 'Сначала забери собаку из питомника.')));
    $this->get('/kennel', ['Purpose' => 'prefetch'])->assertOk();
    $this->get('/kennel', ['Sec-Purpose' => 'prefetch;prerender'])->assertOk();
    $this->get('/kennel', ['X-DogLive-Background' => '1'])->assertOk();
    $this->get('/kennel', ['X-Inertia-Partial-Component' => 'Kennel', 'X-Inertia-Partial-Data' => 'breeds'])->assertOk();
    $this->get('/onboarding')->assertInertia(fn (Assert $page) => $page->where('journal.chapters.0.steps.0.status', 'pending'));
    $this->get('/kennel')->assertInertia(fn (Assert $page) => $page->where('onboarding.hint.stepId', 'adopt-dog'));
    $this->patch('/onboarding/hints', ['enabled' => false])->assertRedirect();
    $this->get('/kennel')->assertInertia(fn (Assert $page) => $page->where('onboarding.hint', null));
    $this->get('/onboarding')->assertInertia(fn (Assert $page) => $page
        ->where('journal.enabled', false)
        ->where('journal.chapters.0.steps.0.status', 'completed'));
});

test('a journal link targets its step and visits to another player do not count', function () {
    $player = User::factory()->create(['locale' => 'ru']);
    $other = User::factory()->create();
    $dog = Pet::factory()->for($player)->create();
    $this->actingAs($player)->patch('/onboarding/hints', ['enabled' => true]);
    $this->get('/dashboard?quest=learn-skill')->assertInertia(fn (Assert $page) => $page
        ->where('onboarding.hint.stepId', 'learn-skill')
        ->where('onboarding.hint.anchor', 'quest-tab-skills'));
    $this->get(route('players.achievements', $other->username))->assertInertia(fn (Assert $page) => $page
        ->where('onboarding.hint', null));
    expect(app(QuestJournal::class)->journal($player->refresh())['completed'])->not->toContain('inspect-achievements');
    $this->get(route('players.achievements', $player->username))->assertOk();
    $this->get(route('pets.pedigree', $dog))->assertOk();
    expect(app(QuestJournal::class)->journal($player->refresh())['completed'])->toContain('inspect-achievements', 'inspect-pedigree');
    $this->get('/pet-market')->assertInertia(fn (Assert $page) => $page->where('onboardingVisit.stepId', 'inspect-market'));
    $this->get('/pet-market')->assertInertia(fn (Assert $page) => $page->where('onboardingVisit', null));
});

test('the entry hint uses the same half-open registration window as the event page', function () {
    $this->freezeSecond();
    $owner = User::factory()->create();
    Pet::factory()->for($owner)->create();
    $event = GameEvent::factory()->create(['registration_opens_at' => now(), 'closes_at' => now()->addMinute()]);
    $this->actingAs($owner)->patch(route('onboarding.hints'), ['enabled' => true])->assertRedirect();
    $url = route('game-events.show', ['gameEvent' => $event, 'quest' => 'enter-event']);

    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('event.canRegister', true)
        ->where('onboarding.hint.url', route('game-events.show', $event, false)));

    $this->travelTo($event->closes_at);
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('event.canRegister', false)
        ->where('onboarding.hint.url', route('game-events.index', absolute: false)));
});
