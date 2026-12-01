<?php

use App\Models\BreedingListing;
use App\Models\BreedingLitter;
use App\Models\BreedingPartner;
use App\Models\Dog;
use App\Models\Pet;
use App\Models\Puppy;
use App\Models\User;
use Database\Seeders\BreedingCatalogueSeeder;
use Database\Seeders\DogSeeder;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    $this->freezeSecond();
});

test('a single dog can be selected, bred and bring a puppy home', function (string $locale, int $width, string $colorScheme) {
    $this->seed([DogSeeder::class, BreedingCatalogueSeeder::class]);
    $breed = Dog::query()->where('breed', 'german_shepherd')->firstOrFail();
    $owner = User::factory()->create(['locale' => $locale, 'experience' => '1500', 'coins' => 1000, 'pet_slots' => 2]);
    $mother = Pet::factory()->female()->for($owner)->for($breed)->create(['name' => 'Milo']);
    $this->actingAs($owner->refresh());
    [$choose, $forecast, $expected, $keep, $confirm] = $locale === 'ru'
        ? ['Выбери собаку', 'Прогноз щенков', 'Ожидаемые помёты', 'Оставить щенка', 'Подтвердить']
        : ['Choose a dog', 'Puppy forecast', 'Expected litters', 'Keep puppy', 'Confirm'];

    $page = visit(route('breeding.index', absolute: false), [
        'viewport' => ['width' => $width, 'height' => 900], 'colorScheme' => $colorScheme,
    ]);
    $page->assertSelected('#breeding-dog', '')
        ->assertScript('document.querySelector("#breeding-dog").selectedOptions[0].textContent.trim()', $choose)
        ->select('#breeding-dog', (string) $mother->id)
        ->assertSelected('#breeding-dog', (string) $mother->id)
        ->click('.breeding-offer .ui-button')
        ->assertSeeIn('.breeding-preview', $forecast)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(fullPage: true, filename: 'breeding-forecast-'.$locale.'-'.$width)
        ->click('.breeding-confirm > .ui-button')
        ->assertPresent('[role="dialog"]')
        ->click('[role="dialog"] .ui-button--primary')
        ->assertMissing('[role="dialog"]')
        ->assertSee($expected);

    $litter = BreedingLitter::query()->sole();
    expect($owner->fresh()->coins)->toBe(900);
    $this->assertDatabaseCount('breeding_litters', 1);
    $this->travel(15)->seconds();
    $page->script('performance.now = ((original) => () => original() + 15000)(performance.now.bind(performance))');
    $page->assertMissing('.breeding-pregnancy')
        ->assertPresent('.puppy-card')
        ->assertSee($keep)
        ->click('.puppy-card:first-child .puppy-actions .ui-button--primary')
        ->assertPresent('#puppy-keep-name')
        ->fill('#puppy-keep-name', 'Nova')
        ->press($confirm)
        ->assertMissing('[role="dialog"]')
        ->assertPresent('#pet-care')
        ->assertSee('Nova')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(fullPage: false, filename: 'breeding-puppy-home-'.$locale.'-'.$width)
        ->assertNoJavaScriptErrors();

    $puppy = Puppy::query()->whereNotNull('pet_id')->sole();
    $this->assertDatabaseHas('puppies', ['id' => $puppy->id, 'status' => 'placed', 'user_id' => $owner->id]);
    $this->assertDatabaseHas('pets', ['id' => $puppy->pet_id, 'name' => 'Nova', 'user_id' => $owner->id]);
    expect(Pet::query()->findOrFail($puppy->pet_id)->born_at->equalTo($litter->born_at))->toBeTrue();
    expect($owner->pets()->active()->count())->toBe(2);
    $this->assertDatabaseCount('puppy_placements', 1);
})->with([
    'English desktop light' => ['en', 1440, 'light'],
    'Russian mobile dark' => ['ru', 390, 'dark'],
]);

test('the owner can breed a new catalogue dog and find its puppy in their profile', function (string $breedSlug, string $breedName) {
    $this->seed([DogSeeder::class, BreedingCatalogueSeeder::class]);
    $breed = Dog::query()->where('breed', $breedSlug)->sole();
    $father = BreedingPartner::query()->where('code', 'system_'.$breedSlug.'_male')->sole()->pet;
    $owner = User::factory()->create(['locale' => 'en', 'experience' => '1500', 'coins' => 1000, 'pet_slots' => 2]);
    $mother = Pet::factory()->female()->for($owner)->for($breed)->create(['name' => 'Milo']);
    $this->actingAs($owner->refresh());

    $page = visit(route('breeding.index', absolute: false));
    $page->select('#breeding-dog', (string) $mother->id)
        ->click('.breeding-offer .ui-button')
        ->assertSeeIn('.breeding-preview', 'Puppy forecast')
        ->assertSeeIn('.breeding-parents', $mother->name)
        ->assertSeeIn('.breeding-parents', $father->name)
        ->click('.breeding-confirm > .ui-button')
        ->assertPresent('[role="dialog"]')
        ->click('[role="dialog"] .ui-button--primary')
        ->assertSeeIn('.breeding-pregnancy', $mother->name);

    $litter = BreedingLitter::query()->sole();
    $birthDelay = (int) config('doglive.breeding_birth_seconds');
    $this->travelTo($litter->born_at);
    $page->script('performance.now = ((original) => () => original() + '.($birthDelay * 1000).')(performance.now.bind(performance))');
    $page->assertMissing('.breeding-pregnancy')
        ->assertSeeIn('.puppy-card:first-child .breeding-parent-identity', $breedName);

    expect($litter->fresh()->delivered_at)->not->toBeNull();
    expect($litter->puppies()->count())->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(5);

    $page->click('.puppy-card:first-child .puppy-actions .ui-button--primary')
        ->fill('#puppy-keep-name', 'Nova')
        ->press('Confirm')
        ->assertSeeIn('.pet-hero h1', 'Nova')
        ->assertSeeIn('.pet-hero-breed', $breedName);

    $puppy = $litter->puppies()->whereNotNull('pet_id')->sole();
    $this->assertDatabaseHas('pets', [
        'id' => $puppy->pet_id,
        'user_id' => $owner->id,
        'dog_id' => $breed->id,
        'name' => 'Nova',
        'father_id' => $father->id,
        'mother_id' => $mother->id,
    ]);

    $page->navigate(route('players.show', $owner, absolute: false))
        ->assertSeeIn('.player-dog:has(a[aria-label="Open Nova"])', $breedName)
        ->click('a[aria-label="Open Nova"]')
        ->assertQueryStringHas('pet', (string) $puppy->pet_id)
        ->assertSeeIn('.pet-hero h1', 'Nova')
        ->click('[role="tab"]:has-text("Pedigree")')
        ->click('a[href="'.route('pets.pedigree', $puppy->pet_id, absolute: false).'"]')
        ->assertSeeIn('.pedigree-branch.is-root > .pedigree-dog', 'Nova')
        ->assertSeeIn('.pedigree-parents', $mother->name)
        ->assertSeeIn('.pedigree-parents', $father->name)
        ->assertNoJavaScriptErrors();
})->with([
    'Border Collie' => ['border_collie', 'Border Collie'],
    'Labrador Retriever' => ['labrador_retriever', 'Labrador Retriever'],
    'Siberian Husky' => ['siberian_husky', 'Siberian Husky'],
    'Beagle' => ['beagle', 'Beagle'],
    'Pembroke Welsh Corgi' => ['pembroke_welsh_corgi', 'Pembroke Welsh Corgi'],
    'Miniature Schnauzer' => ['miniature_schnauzer', 'Miniature Schnauzer'],
    'Whippet' => ['whippet', 'Whippet'],
    'Rottweiler' => ['rottweiler', 'Rottweiler'],
    'Shiba Inu' => ['shiba_inu', 'Shiba Inu'],
    'Newfoundland' => ['newfoundland', 'Newfoundland'],
]);

test('the stud offer form preserves its saved fee and updates the visible offer', function () {
    $owner = User::factory()->create(['locale' => 'en', 'experience' => '1500']);
    $father = Pet::factory()->for($owner)->create(['name' => 'Leo']);
    $listing = BreedingListing::factory()->for($owner)->for($father, 'pet')->create(['price' => 725, 'is_active' => true]);
    $this->actingAs($owner->refresh());

    $page = visit(route('breeding.index', ['pet' => $father->id], absolute: false));
    $page->assertValue('#breeding-price', '725')
        ->fill('#breeding-price', '900')
        ->press('Publish or update offer')
        ->assertSeeIn('.breeding-own-offer', '900 coins')
        ->assertValue('#breeding-price', '900')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('breeding_listings', ['id' => $listing->id, 'price' => 900, 'is_active' => true]);
    $this->assertDatabaseCount('breeding_listings', 1);
});
