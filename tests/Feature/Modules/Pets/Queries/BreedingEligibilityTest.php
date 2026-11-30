<?php

use App\Models\Dog;
use App\Models\Pet;
use App\Models\PetDisease;
use App\Models\User;
use App\Modules\Pets\Queries\BreedingEligibility;
use Illuminate\Support\Facades\DB;

test('a breeding parent becomes eligible exactly at the age and cooldown boundaries', function () {
    $this->freezeSecond();
    $at = now();
    $pet = Pet::factory()->make(['born_at' => $at->subDays(18)->addSecond()]);
    $eligibility = app(BreedingEligibility::class);

    expect($eligibility->reason($pet, $at))->toBe('breeding.errors.young');
    expect($eligibility->reason($pet, $at->addSecond()))->toBeNull();
    $pet->breeding_available_at = $at->addDays(7);
    expect($eligibility->reason($pet, $pet->breeding_available_at->subSecond()))->toBe('breeding.errors.cooldown');
    expect($eligibility->reason($pet, $pet->breeding_available_at))->toBeNull();
});

test('only explicitly selected system partners bypass age and archival restrictions', function () {
    $this->freezeSecond();
    $at = now();
    $pet = Pet::factory()->make(['retired_at' => $at, 'born_at' => $at]);
    $eligibility = app(BreedingEligibility::class);

    expect($eligibility->reason($pet, $at))->toBe('breeding.errors.retired');
    expect($eligibility->reason($pet, $at, true))->toBeNull();
    $pet->health = 0;
    expect($eligibility->reason($pet, $at, true))->toBe('breeding.errors.unhealthy');
});

test('breeding closes exactly at ten game years', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->make(['born_at' => now()->subDays(120)]);
    $eligibility = app(BreedingEligibility::class);

    expect($eligibility->reason($pet, now()->subSecond()))->toBeNull();
    expect($eligibility->reason($pet, now()))->toBe('breeding.errors.retired');
});

test('an untreated disease prevents breeding despite positive health', function (bool $system) {
    $this->freezeSecond();
    $pet = Pet::factory()->createOne(['health' => 100]);
    PetDisease::factory()->for($pet)->createOne();

    expect(app(BreedingEligibility::class)->reason($pet, now(), $system))->toBe('breeding.errors.unhealthy');
})->with(['player parent' => [false], 'system parent' => [true]]);

test('a recovered disease does not prevent breeding', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->createOne();
    PetDisease::factory()->for($pet)->recovered()->createOne();

    expect(app(BreedingEligibility::class)->reason($pet, now()))->toBeNull();
});

test('non purebred parents are unavailable before choosing a mate', function (bool $system) {
    $this->freezeSecond();
    $pet = Pet::factory()->make(['is_purebred' => false]);

    expect(app(BreedingEligibility::class)->reason($pet, now(), $system))->toBe('breeding.errors.incompatible');
})->with(['player parent' => [false], 'system parent' => [true]]);

test('breeding rejects distant direct ancestry and half siblings while allowing unrelated cousins', function () {
    $dog = Dog::factory()->createOne();
    $owner = User::factory()->createOne();
    $ancestor = Pet::factory()->for($dog)->for($owner)->createOne();
    $child = Pet::factory()->for($dog)->for($owner)->createOne(['father_id' => $ancestor->id]);
    $grandchild = Pet::factory()->for($dog)->for($owner)->createOne(['father_id' => $child->id]);
    $greatGrandchild = Pet::factory()->for($dog)->for($owner)->createOne(['father_id' => $grandchild->id]);
    $halfSibling = Pet::factory()->for($dog)->for($owner)->createOne(['father_id' => $ancestor->id]);
    $cousin = Pet::factory()->for($dog)->for($owner)->createOne(['father_id' => $halfSibling->id]);
    $eligibility = app(BreedingEligibility::class);

    expect($eligibility->related($ancestor, $greatGrandchild))->toBeTrue();
    expect($eligibility->related($greatGrandchild, $ancestor))->toBeTrue();
    expect($eligibility->related($child, $halfSibling))->toBeTrue();
    expect($eligibility->related($grandchild, $cousin))->toBeFalse();
});

test('cousins with deep shared ancestry use a single ancestor lookup per generation', function () {
    $factory = Pet::factory()->for(Dog::factory()->createOne())->for(User::factory()->createOne());
    $commonAncestor = $factory->createOne();
    $first = $commonAncestor;
    $second = $commonAncestor;

    for ($depth = 0; $depth < 4; $depth++) {
        $first = $factory->createOne(['father_id' => $first->id]);
        $second = $factory->createOne(['mother_id' => $second->id]);
    }

    $eligibility = app(BreedingEligibility::class);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $related = $eligibility->related($first, $second);
        $queryCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($related)->toBeFalse();
    expect($queryCount)->toBeLessThanOrEqual(4);
});

test('corrupted ancestral cycles terminate and make the affected parent unavailable for breeding', function () {
    $dog = Dog::factory()->createOne();
    $owner = User::factory()->createOne();
    $first = Pet::factory()->for($dog)->for($owner)->createOne();
    $second = Pet::factory()->for($dog)->for($owner)->createOne();
    $unrelated = Pet::factory()->for($dog)->for($owner)->createOne();
    $first->forceFill(['father_id' => $second->id])->save();
    $second->forceFill(['father_id' => $first->id])->save();

    expect(app(BreedingEligibility::class)->related($first, $unrelated))->toBeTrue();
});

test('repeated eligibility checks observe changes to intermediate ancestors', function () {
    $factory = Pet::factory()->for(Dog::factory()->createOne())->for(User::factory()->createOne());
    $ancestor = $factory->createOne();
    $intermediate = $factory->createOne();
    $descendant = $factory->createOne(['father_id' => $intermediate->id]);
    $eligibility = app(BreedingEligibility::class);

    expect($eligibility->related($descendant, $ancestor))->toBeFalse();

    $intermediate->update(['mother_id' => $ancestor->id]);
    expect($eligibility->related($descendant, $ancestor))->toBeTrue();

    $intermediate->update(['mother_id' => null]);
    expect($eligibility->related($descendant, $ancestor))->toBeFalse();
});
