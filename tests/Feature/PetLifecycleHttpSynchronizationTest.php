<?php

use App\Models\DogWorkOffer;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetSaleListing;
use App\Models\User;
use App\Modules\Pets\Actions\StartPetCare;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('a rejected HTTP pet activity settles the owner once and preserves the lifecycle changes', function (string $activity, bool $boarding) {
    $this->freezeSecond();
    $user = User::factory()->create([
        'coins' => 10,
        'boarding_plan' => $boarding ? 'cheap' : 'off',
        'boarding_enabled_at' => $boarding ? now() : null,
        'last_seen_at' => now(),
    ]);
    $pet = Pet::factory()->for($user)->create(['health' => 0]);
    Pet::factory()->for($user)->create();
    $this->travel(90)->minutes();
    $token = (string) Str::uuid();
    [$url, $payload] = match ($activity) {
        'care' => [route('pets.care.store', $pet), ['variant' => 'water', 'items' => [], 'token' => $token]],
        'work' => [route('dog-work.store'), ['pet_id' => $pet->id, 'offer_id' => DogWorkOffer::factory()->create()->id, 'token' => $token]],
    };

    DB::enableQueryLog();
    try {
        $this->actingAs($user)->post($url, $payload)->assertSessionHasErrors($activity);
        $queries = array_column(DB::getQueryLog(), 'query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($pet->fresh()->died_at)->not->toBeNull();
    expect($user->fresh()->last_seen_at)->toEqual(now());
    expect($user->fresh()->coins)->toBe($boarding ? 9 : 10);
    $this->assertDatabaseCount('pet_care_actions', 0);
    $this->assertDatabaseCount('dog_work_shifts', 0);
    $ownerPetLocks = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from "pets"')
        && str_ends_with($sql, 'order by "id" asc for update'));
    expect($ownerPetLocks)->toHaveCount(1);
})->with(['care', 'work'])->with(['boarding off' => [false], 'boarding enabled' => [true]]);

test('a care confirmation settled by boarding reports the completion to the player', function () {
    $this->freezeSecond();
    $user = User::factory()->create([
        'coins' => 10, 'boarding_plan' => 'cheap', 'boarding_enabled_at' => now(), 'last_seen_at' => now(),
    ]);
    $pet = Pet::factory()->for($user)->create(['hydration' => 20, 'hydration_max' => 100]);
    $care = app(StartPetCare::class)->handle($user, $pet->id, 'water', [], (string) Str::uuid());
    $this->travel(90)->minutes();

    $this->actingAs($user)->post(route('pets.care.complete', $pet), ['token' => $care->token])
        ->assertSessionHasNoErrors()->assertRedirect()
        ->assertInertiaFlash('toast.type', 'success');

    expect($care->fresh()->completed_at)->not->toBeNull();
    expect($user->fresh()->coins)->toBe(9);
});

test('a sellers pending event does not prevent the buyers lifecycle from settling', function () {
    $this->freezeSecond();
    $seller = User::factory()->create();
    $listedPet = Pet::factory()->for($seller)->create();
    $listing = PetSaleListing::factory()->for($listedPet)->create();
    $event = GameEvent::factory()->create(['closes_at' => now()->subSecond()]);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($seller)->create();
    $buyer = User::factory()->create(['coins' => 100]);
    $pet = Pet::factory()->for($buyer)->create(['health' => 0]);

    $this->actingAs($buyer)->postJson(route('pet-market.purchase', $listing), [
        'expected_price' => 100, 'purchase_token' => (string) Str::uuid(),
    ])->assertStatus(503)->assertJsonPath('message', __('events.errors.processing'));

    expect($pet->fresh()->died_at)->toEqual(now());
    expect($entry->fresh()->snapshot)->toBeNull();
    expect($listedPet->fresh()->user_id)->toBe($seller->id);
    $this->assertDatabaseCount('pet_sale_purchases', 0);
    $this->assertDatabaseCount('currency_transactions', 0);
});
