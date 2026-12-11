<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\Generators\GameEventRosterParticipant;
use App\Modules\Pets\Generators\GameEventShowFamily;

/** @phpstan-import-type Breed from GameEventRosterParticipant */
final class GameEventRoster
{
    public const SHOW_FAMILY_VERSION = 1;

    public function __construct(
        private GameEventRosterParticipant $participants,
        private GameEventRandomness $randomness,
    ) {}

    /** The caller holds the event lock, or has just created it in its transaction. */
    public function initialize(GameEvent $event): void
    {
        if ($event->status === 'registration' && $this->needsInitialization($event)) {
            $this->synchronize($event);
        }
    }

    public function needsInitialization(GameEvent $event): bool
    {
        return ! is_int($event->rules['starting_npc_count'] ?? null) || $event->rules['starting_npc_count'] < 0
            || ($this->familyShow($event) && ($event->rules['show_family_roster']['version'] ?? 0) < self::SHOW_FAMILY_VERSION);
    }

    /** A paid entry or its refund and the corresponding roster change share the event transaction. */
    public function synchronize(GameEvent $event): void
    {
        $storedTarget = $event->rules['starting_npc_count'] ?? null;
        $target = is_int($storedTarget) && $storedTarget >= 0 ? $storedTarget : $this->initialSize($event);
        $players = $target === 0 ? 0
            : $event->entries()->where('is_npc', false)->whereIn('status', ['registered', 'frozen'])->count();
        $wanted = max(0, $target - $players);
        $npcs = $event->entries()->where('is_npc', true)->where('status', 'registered')->orderBy('id')->pluck('id');
        if ($npcs->count() > $wanted) {
            $event->entries()->whereKey($npcs->slice($wanted)->values()->all())->delete();
            $npcs = $npcs->take($wanted);
        }

        $rules = [...$event->rules, 'starting_npc_count' => $target];
        $familyShow = $this->familyShow($event);
        $upgrade = $familyShow && ($rules['show_family_roster']['version'] ?? 0) < self::SHOW_FAMILY_VERSION;
        if ($upgrade || $npcs->count() < $wanted) {
            $breeds = $familyShow ? ($rules['show_family_roster']['breeds'] ?? []) : [];
            if ($breeds === [] && $target > 0) {
                $pool = $this->breeds($event);
                $breeds = $familyShow ? $this->familyBreeds($event->seed, $target, $pool) : $pool;
            }
            if ($wanted > 0 && $breeds === []) {
                return;
            }
            $existing = $upgrade && $npcs->isNotEmpty()
                ? $event->entries()->whereKey($npcs->all())->orderBy('id')->get()->all() : [];
            if ($wanted > 0 && ! $this->writeParticipants($event, $breeds, $upgrade ? 0 : $npcs->count(), $wanted, $existing)) {
                return;
            }
            if ($familyShow) {
                $rules['show_family_roster'] = ['version' => self::SHOW_FAMILY_VERSION, 'breeds' => $breeds];
            }
        }
        if ($rules !== $event->rules) {
            $event->update(['rules' => $rules]);
        }
    }

    /**
     * @param  non-empty-list<Breed>  $breeds
     * @param  array<int,GameEventEntry>  $existing
     */
    private function writeParticipants(GameEvent $event, array $breeds, int $firstSlot, int $wanted, array $existing): bool
    {
        $offset = (int) hexdec(substr(hash('sha256', $event->seed.':roster-breeds'), 0, 8));
        $rows = [];
        $updated = [];
        for ($slot = $firstSlot; $slot < $wanted; $slot++) {
            $key = $event->seed.':roster:'.$slot;
            $breed = $this->familyShow($event) ? $breeds[intdiv($slot, GameEventShowFamily::SIZE)] : $breeds[($offset + $slot) % count($breeds)];
            $participant = $this->participants->generate($event->discipline, $event->rules, $event->seed, $slot, $breed, $event->id);
            if ($participant === null) {
                return false;
            }
            if (isset($existing[$slot])) {
                $entry = $existing[$slot];
                $participant['snapshot'] = array_replace($participant['snapshot'], array_intersect_key($entry->snapshot ?? [],
                    array_flip(['name', 'states', 'stats', 'potentials', 'skills', 'exterior', 'career_experience', 'gear', 'modifiers'])));
                $participant['snapshot']['profile']['name'] = $participant['snapshot']['name'];
                $updated[] = $entry->fill($participant);

                continue;
            }
            $entry = new GameEventEntry([
                ...$participant, 'game_event_id' => $event->id, 'is_npc' => true, 'status' => 'registered', 'fee' => 0, 'gear_ids' => [],
                'operation_token' => $this->randomness->token($key.':event:'.$event->id),
                'registration_hash' => hash('sha256', $key),
            ]);
            $rows[] = $entry->updateTimestamps()->getAttributes();
        }
        foreach ($updated as $entry) {
            $entry->save();
        }
        if ($rows !== []) {
            GameEventEntry::query()->insert($rows);
        }

        return true;
    }

    private function familyShow(GameEvent $event): bool
    {
        return $event->discipline === 'conformation' && EventRegulationData::isRegulated($event);
    }

    /**
     * @param  list<Breed>  $pool
     * @return list<Breed>
     */
    private function familyBreeds(string $seed, int $target, array $pool): array
    {
        if ($pool === []) {
            return [];
        }
        $offset = (int) hexdec(substr(hash('sha256', $seed.':roster-breeds'), 0, 8));
        $breeds = [];
        for ($slot = 0; $slot < $target; $slot += GameEventShowFamily::SIZE) {
            $breeds[] = $pool[($offset + intdiv($slot, GameEventShowFamily::SIZE)) % count($pool)];
        }

        return $breeds;
    }

    private function initialSize(GameEvent $event): int
    {
        return EventRegulationData::isGroupRing($event) ? 0
            : $this->randomness->rosterTarget($event->seed, (int) ($event->rules['field_size'] ?? 8));
    }

    /** @return list<Breed> */
    private function breeds(GameEvent $event): array
    {
        $regulation = EventRegulationData::rules($event);
        $query = Dog::query()->orderBy('id');
        if (isset($regulation['breedId'])) {
            $query->whereKey($regulation['breedId']);
        }
        $requiredRegistry = match (true) {
            ($regulation['system'] ?? '') === 'fci' => 'recognized_fci',
            EventRegulationData::isRegulated($event) && $event->discipline === 'conformation' => 'recognized_rkf',
            default => null,
        };
        $breeds = [];
        foreach ($query->get(['id', 'breed', 'size', 'event_profile']) as $breed) {
            $profile = $breed->eventProfileDefaults();
            if ($requiredRegistry === null || $profile[$requiredRegistry]) {
                $breeds[] = ['id' => $breed->id, 'code' => $breed->breed, 'size' => $breed->size->value, 'profile' => $profile];
            }
        }

        return $breeds;
    }
}
