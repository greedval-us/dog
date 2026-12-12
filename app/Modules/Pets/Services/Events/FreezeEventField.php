<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Queries\GetGameEventParticipation;
use App\Modules\Pets\Queries\GetPetEventProfile;
use App\Modules\Pets\Queries\GetShowGroup;
use App\Modules\Pets\Services\GameEventVirtualFinalists;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** @phpstan-import-type Profile from GetPetEventProfile */
final readonly class FreezeEventField
{
    public function __construct(
        private GetGameEventParticipation $participation,
        private GetShowGroup $groups,
        private GetPetEventProfile $profiles,
        private RegulatedEventRules $rules,
        private GameEventRandomness $randomness,
        private GameEventVirtualFinalists $virtualFinalists,
    ) {}

    /**
     * @param  Collection<int, GameEventEntry>  $entries
     * @param  Collection<int, Pet>  $pets
     * @return array{closedAt:CarbonImmutable,ring:?GroupRingField,profiles:array<int,Profile>}
     */
    public function prepare(GameEvent $event, Collection $entries, Collection $pets): array
    {
        $source = $event->isGroupRing() ? $this->groups->source($event) : null;
        $closedAt = $source === null ? $event->closes_at : $this->groups->freezeAt($event, $source);
        $ring = $source === null ? null : new GroupRingField($event, $source, $entries, $pets, $this->participation, $this->groups);
        $profiles = [];
        if ($event->isRegulated()) {
            if (! isset($event->rules['simulation'])) {
                $event->rules = [...$event->rules, 'simulation' => $this->rules->simulationBalance()];
            }
            $ids = $entries->where('status', 'registered')->where('is_npc', false)->pluck('pet_id')->filter()->all();
            $competitors = $pets->only($ids);
            $competitors->loadMissing(['skills', 'activeDiseaseEpisodes']);
            $profiles = $this->profiles->forPets($competitors->all());
        }

        return ['closedAt' => $closedAt, 'ring' => $ring, 'profiles' => $profiles];
    }

    /** @param Collection<int, GameEventEntry> $entries */
    public function fillVirtualFinalists(GameEvent $event, ?GroupRingField $ring, Collection $entries): void
    {
        if ($ring === null || $ring->source->status !== 'settled') {
            return;
        }

        $target = $this->randomness->rosterTarget($event->seed, $event->fieldSize());
        $admitted = $entries->where('is_npc', false)->where('status', 'frozen')->count();
        if ($admitted < $target) {
            $this->virtualFinalists->fill($event, $ring->source, $target - $admitted);
        }
    }
}
