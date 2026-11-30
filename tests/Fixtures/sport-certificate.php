<?php

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetTitle;

function specialIntegrationReceipt(Pet $pet, int $number, string $region, string $code = 'REG_CACAg'): PetTitle
{
    $at = now()->subHours(20)->addMinutes($number);
    $event = GameEvent::factory()->create([
        'status' => 'settled', 'registration_opens_at' => $at->subDay(), 'closes_at' => $at->subMinutes(15),
        'starts_at' => $at, 'ends_at' => $at->addMinutes(10), 'settled_at' => $at->addMinutes(10),
    ]);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($pet)->for($pet->user)->create(['status' => 'completed']);

    return PetTitle::factory()->for($pet)->create([
        'game_event_entry_id' => $entry->id, 'game_event_id' => $event->id, 'code' => $code,
        'kind' => 'certificate', 'discipline' => 'agility', 'regulation_version' => '2', 'awarded_at' => $at,
        'details' => ['judgeId' => 'proof-judge-'.($number % 2), 'country' => 'RU', 'region' => $region, 'rank' => 'certificate'],
    ]);
}
