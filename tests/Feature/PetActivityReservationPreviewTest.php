<?php

use App\Models\DogWorkOffer;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Modules\Pets\Actions\StartDogWork;
use App\Modules\Pets\Actions\StartPetCare;
use App\Modules\Pets\DTO\StartDogWorkData;
use App\Modules\Pets\Enums\CareRefusal;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetDogWorkBoard;
use App\Modules\Pets\Queries\GetPetCare;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('care and work previews agree with launch at event reservation boundaries', function (string $kind, int $offset, bool $blocked) {
    $this->freezeSecond();
    $offer = $kind === 'work' ? DogWorkOffer::factory()->create(['duration_seconds' => 15]) : null;
    $pet = Pet::factory()->create(['intelligence' => 100, 'obedience' => 100, 'energy' => 100]);
    if ($offer !== null) {
        $pet->skills()->attach($offer->required_skill_id, ['level' => $offer->required_skill_level]);
    }
    config(['pet_care.options.home.duration' => 15]);
    $event = GameEvent::factory()->create(['closes_at' => now()->addSeconds($offset)]);
    GameEventEntry::factory()->for($event, 'event')->create(['user_id' => $pet->user_id, 'pet_id' => $pet->id]);

    if ($offer === null) {
        $view = app(GetPetCare::class)->handle($pet->user, $pet->id, 'en');
        $option = collect($view['options'])->firstWhere('id', 'home');
        expect($option['reasonCode'])->toBe($blocked ? 'event_reserved' : null);
        $reason = $option['reason'];
        $launch = fn () => app(StartPetCare::class)->handle($pet->user, $pet->id, 'home', [], (string) Str::uuid());
    } else {
        $view = app(GetDogWorkBoard::class)->handle($pet->user, $offer->board, $pet->id, 'en');
        $reason = $view['offers'][0]['reason'];
        $launch = fn () => app(StartDogWork::class)->handle($pet->user, $pet->id, new StartDogWorkData($offer->id, (string) Str::uuid()));
    }
    expect($reason)->toBe($blocked ? 'events.errors.reserved' : null);
    if ($blocked) {
        expect($launch)->toThrow(function (PetUnavailable $exception) {
            expect($exception->getMessage())->toBe('events.errors.reserved');
            expect($exception->reason)->toBe(CareRefusal::EventReserved);
        });
        $this->assertDatabaseCount('pet_care_actions', 0);
        $this->assertDatabaseCount('dog_work_shifts', 0);
        expect($pet->fresh()->activity)->toBeNull();
    } else {
        $launch();
        expect($pet->fresh()->activity)->not->toBeNull();
    }
})->with(['care', 'work'])->with([
    'overlap' => [10, true],
    'touching reservation' => [15, true],
    'ends before reservation' => [16, false],
]);

test('a reservation remains visible when care energy eligibility can change on the client', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create(['energy' => 3]);
    $event = GameEvent::factory()->create(['closes_at' => now()->addSeconds(1)]);
    GameEventEntry::factory()->for($event, 'event')->create(['user_id' => $pet->user_id, 'pet_id' => $pet->id]);

    $view = app(GetPetCare::class)->handle($pet->user, $pet->id, 'en');

    expect(collect($view['options'])->firstWhere('id', 'home')['reasonCode'])->toBe('event_reserved');
});

test('care preview checks reservations once for all options and includes group members', function () {
    $this->freezeSecond();
    $pet = Pet::factory()->create(['energy' => 100]);
    $event = GameEvent::factory()->create([
        'discipline' => 'couple', 'closes_at' => now()->addSeconds(10),
        'rules' => ['version' => 3, 'regulation' => ['format' => 'couple_ring']],
    ]);
    GameEventEntry::factory()->for($event, 'event')->create(['plan' => ['member_ids' => [$pet->id]]]);
    $reservationQueries = [];
    DB::listen(function ($query) use (&$reservationQueries): void {
        if (str_contains($query->sql, 'game_event_entries')) {
            $reservationQueries[] = $query->sql;
        }
    });

    $view = app(GetPetCare::class)->handle($pet->user, $pet->id, 'en');

    expect(collect($view['options'])->firstWhere('id', 'home')['reasonCode'])->toBe('event_reserved');
    expect($reservationQueries)->toHaveCount(1);
});

test('cancelled entries and documentary progeny events do not reserve care time', function (string $discipline, string $status) {
    $this->freezeSecond();
    $pet = Pet::factory()->create(['energy' => 100]);
    $event = GameEvent::factory()->create(['discipline' => $discipline, 'closes_at' => now()->addSeconds(1)]);
    GameEventEntry::factory()->for($event, 'event')->create(['user_id' => $pet->user_id, 'pet_id' => $pet->id, 'status' => $status]);

    $view = app(GetPetCare::class)->handle($pet->user, $pet->id, 'en');

    expect(collect($view['options'])->firstWhere('id', 'home')['reasonCode'])->toBeNull();
})->with([
    ['agility', 'cancelled'],
    ['progeny', 'registered'],
]);
