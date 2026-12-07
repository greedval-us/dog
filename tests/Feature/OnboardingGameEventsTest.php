<?php

use App\Models\Dog;
use App\Models\User;
use App\Modules\Onboarding\QuestCatalog;
use App\Modules\Onboarding\QuestJournal;
use App\Modules\Pets\Actions\CompletePetCare;
use App\Modules\Pets\Actions\StartPetCare;
use App\Modules\Pets\Exceptions\PetUnavailable;
use Database\Seeders\DogSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

test('a player earns the first friendship badge only after adoption and a finished play session', function () {
    $this->withoutVite();
    $this->freezeSecond();
    $this->seed(DogSeeder::class);
    $user = User::factory()->create(['coins' => 300]);
    $journal = app(QuestJournal::class);
    $journal->setHints($user, true);
    $this->actingAs($user)->get(route('kennel.index'))->assertOk();
    $breed = Dog::query()->where('breed', 'german_shepherd')->sole();
    $this->post(route('kennel.store'), ['dog_id' => $breed->id, 'name' => '', 'age_months' => 3])
        ->assertSessionHasErrors('name');
    expect($journal->journal($user->refresh())['completed'])->not->toContain('adopt-dog');

    $this->post(route('kennel.store'), ['dog_id' => $breed->id, 'name' => 'Sunny', 'age_months' => 3])
        ->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
    $pet = $user->pets()->sole();
    $activity = app(StartPetCare::class)->handle($user, $pet->id, 'attention', [], (string) Str::uuid());
    $complete = app(CompletePetCare::class);
    expect(fn () => $complete->handle($user, $pet->id, $activity->token))->toThrow(PetUnavailable::class);
    expect($journal->journal($user->refresh())['completed'])->toContain('visit-kennel', 'adopt-dog')
        ->not->toContain('play-together')
        ->and($user->coins)->toBe(300);

    $this->travelTo($activity->ends_at);
    $complete->handle($user, $pet->id, $activity->token);
    $complete->handle($user, $pet->id, $activity->token);
    $state = $journal->journal($user->refresh());
    expect($state['completed'])->toContain('play-together')
        ->and($state['earned'])->toBe(['first-friend'])
        ->and($user->coins)->toBe(325);
});

test('every quest step has unique identity, localized guidance and a real destination', function () {
    $steps = [];
    $badges = [];
    $translations = app('translator')->get('onboarding', [], 'ru');
    foreach (QuestCatalog::chapters() as $chapter) {
        expect($chapter['coins'])->toBeGreaterThan(0)
            ->and($badges)->not->toContain($chapter['badge']);
        $badges[] = $chapter['badge'];
        foreach ([$chapter['title'], $chapter['badge']] as $label) {
            expect($translations)->toHaveKey($label);
        }
        foreach ($chapter['steps'] as $id => $step) {
            expect($steps)->not->toContain($id);
            $steps[] = $id;
            expect($translations[$step['title']])->toBeString()->not->toBe('')
                ->and($translations[$step['hint']])->toBeString()->not->toBe('');
            foreach ([$step['route'], ...$step['pages']] as $route) {
                expect(Route::has($route))->toBeTrue();
            }
            if (str_starts_with($step['event'], 'view:')) {
                expect(Route::has(substr($step['event'], 5)))->toBeTrue();
            }
        }
    }
});
