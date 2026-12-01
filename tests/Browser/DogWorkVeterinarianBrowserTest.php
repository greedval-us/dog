<?php

use App\Models\Dog;
use App\Models\DogWorkOffer;
use App\Models\DogWorkShift;
use App\Models\Pet;
use App\Models\Skill;
use App\Models\User;
use App\Models\VeterinaryVisit;
use Database\Seeders\DogSeeder;
use Database\Seeders\DogWorkTypeSeeder;
use Database\Seeders\PetHistorySeeder;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false, 'doglive.dog_work_daily_offers' => 100]);
    $this->travelTo(now()->startOfDay()->addHours(12));
});

test('each breed can earn a work reward and receive a checkup with both results in its history', function (string $breed) {
    $this->seed([DogSeeder::class, DogWorkTypeSeeder::class, PetHistorySeeder::class]);
    $dog = Dog::query()->where('breed', $breed)->sole();
    $owner = User::factory()->create(['locale' => 'en', 'coins' => 500]);
    $pet = Pet::factory()->for($owner)->for($dog)->create([
        'name' => 'Milo',
        'agility' => $dog->agility_potential,
        'obedience' => $dog->obedience_potential,
        'intelligence' => $dog->intelligence_potential,
        'health' => $dog->health_max * 0.65,
    ]);
    $skill = Skill::query()->where('code', 'search')->sole();
    $pet->skills()->attach($skill, ['level' => 1]);
    $this->actingAs($owner->refresh());
    $dashboard = route('dashboard', ['pet' => $pet->id], absolute: false);
    $job = '.dog-work-job:has(h2:text-is("Lost items in the park"))';
    $takeJob = $job.' .dog-work-job-footer button';

    $page = visit(route('dog-work.index', ['pet' => $pet->id], absolute: false));
    $page->assertSelected('#work-dog', $pet->id)
        ->assertSeeIn($job, 'Take job')
        ->click($takeJob)
        ->assertSeeIn('.dog-work-shift', 'Lost items in the park')
        ->assertSeeIn('.dog-work-shift', $pet->name)
        ->assertPresent('.dog-work-timer');

    $offer = DogWorkOffer::query()->where('code', 'park_lost_items')->sole();
    $shift = DogWorkShift::query()->where('pet_id', $pet->id)->sole();
    $this->assertDatabaseHas('dog_work_shifts', [
        'id' => $shift->id,
        'dog_work_offer_id' => $offer->id,
        'completed_at' => null,
    ]);
    $this->assertDatabaseCount('currency_transactions', 0);

    $this->travelTo($shift->ends_at);
    $elapsedMilliseconds = ($shift->ends_at->getTimestamp() - $shift->started_at->getTimestamp()) * 1000;
    $page->script("performance.now = ((original) => () => original() + {$elapsedMilliseconds})(performance.now.bind(performance))");
    $page->press('Collect reward')
        ->assertSeeIn($job, 'Completed')
        ->assertMissing('.dog-work-shift')
        ->refresh()
        ->assertSeeIn($job, 'Completed')
        ->assertDisabled($takeJob)
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('dog_work_shifts', [
        'id' => $shift->id,
        'completed_at' => $shift->ends_at->toDateTimeString(),
        'cancelled_at' => null,
    ]);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 600]);
    $this->assertDatabaseHas('currency_transactions', [
        'user_id' => $owner->id,
        'currency' => 'coins',
        'amount' => 100,
        'operation_key' => 'dog-work:'.$shift->id.':coins',
        'balance_before' => 500,
        'balance_after' => 600,
    ]);
    $this->assertDatabaseCount('currency_transactions', 1);

    $checkup = '.vet-service:has(h2:text-is("Weekly checkup"))';
    $page->navigate($dashboard)
        ->assertSeeIn('.pet-hero', $dog->name['en'])
        ->click('Schedule')
        ->assertSelected('#vet-dog', $pet->id)
        ->assertSeeIn('.vet-health', '65%')
        ->assertSeeIn($checkup, 'Restores up to 10% of maximum health.')
        ->assertSeeIn($checkup, 'Pay 60 coins')
        ->click($checkup.' button')
        ->assertSeeIn($checkup, 'Your dog has already had its weekly checkup.')
        ->assertSeeIn('.vet-health', '75%')
        ->click('Recent visits')
        ->assertSeeIn('.vet-history li', 'Weekly checkup')
        ->assertSeeIn('.vet-history li', '60 coins')
        ->assertNoJavaScriptErrors();

    $visit = VeterinaryVisit::query()->where('pet_id', $pet->id)->sole();
    $this->assertDatabaseHas('veterinary_visits', [
        'id' => $visit->id,
        'user_id' => $owner->id,
        'service' => 'checkup',
        'price_paid' => 60,
    ]);
    $this->assertDatabaseHas('pets', ['id' => $pet->id, 'health' => $dog->health_max * 0.75, 'activity' => null]);
    $this->assertDatabaseHas('currency_transactions', [
        'id' => $visit->currency_transaction_id,
        'user_id' => $owner->id,
        'currency' => 'coins',
        'amount' => -60,
        'balance_before' => 600,
        'balance_after' => 540,
    ]);

    $historyTab = '[role="tab"]:text-is("History")';
    $completedWork = '.pet-history-entry:has(.pet-history-stage.is-completed):has-text("Lost items in the park")';
    $completedCheckup = '.pet-history-entry:has(h3:text-is("Veterinary checkup"))';
    $page->navigate($dashboard)
        ->click($historyTab)
        ->assertSeeIn($completedWork, '+100')
        ->assertSeeIn($completedCheckup, '-60')
        ->refresh()
        ->click($historyTab)
        ->assertSeeIn($completedWork, '+100')
        ->assertSeeIn($completedCheckup, '75%')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('pet_history_entries', [
        'pet_id' => $pet->id,
        'source_key' => 'work:'.$shift->id.':completed',
        'event_code' => 'work',
    ]);
    $this->assertDatabaseHas('pet_history_entries', [
        'pet_id' => $pet->id,
        'source_key' => 'veterinary:'.$visit->id.':completed',
        'event_code' => 'veterinary.checkup',
    ]);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 540]);
    $this->assertDatabaseCount('dog_work_shifts', 1);
    $this->assertDatabaseCount('veterinary_visits', 1);
    $this->assertDatabaseCount('currency_transactions', 2);
})->with([
    'border_collie',
    'labrador_retriever',
    'siberian_husky',
    'beagle',
    'pembroke_welsh_corgi',
    'miniature_schnauzer',
    'whippet',
    'rottweiler',
    'shiba_inu',
    'newfoundland',
]);
