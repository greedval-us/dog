<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetSportRecord;
use App\Models\PetTitle;
use App\Modules\Pets\Calculators\EventChampionshipRules;
use App\Modules\Pets\Calculators\RegionalSportChampionships;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\SpecialExhibitionChampionships;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\EventTitleCredentialData;
use App\Modules\Pets\Queries\GetPetEventProfile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

final class RegulatedEventProgress
{
    public function __construct(
        private EventChampionshipRules $rules,
        private GetPetEventProfile $profiles,
        private SpecialExhibitionChampionships $specialShows,
        private RegionalSportChampionships $regionalSports,
        private EventTitleRecorder $titles,
    ) {}

    /**
     * Read the locked competitors after this event's individual awards are recorded.
     *
     * @param  Collection<int, Pet>  $pets
     * @return array<int,array{profile:array<string,mixed>,credentials:list<array<string,mixed>>}>
     */
    public function prepare(GameEvent $event, Collection $pets): array
    {
        if ($pets->isEmpty()) {
            return [];
        }
        if (in_array($event->discipline, ['couple', 'breeders'], true)) {
            $pets->load('sportRecords');

            return [];
        }
        $pets->load(['dog', 'sportRecords', 'titles' => fn (Relation $titles) => $titles->where('kind', 'championship')]);

        $credentials = $this->credentialsByPet($pets->modelKeys(), $event);
        $prepared = [];
        foreach ($this->profiles->forPets($pets->all()) as $id => $profile) {
            $prepared[$id] = ['profile' => $profile, 'credentials' => $credentials[$id] ?? []];
        }

        return $prepared;
    }

    /**
     * The event processor owns the transaction and holds the pet lock.
     *
     * @param  array{profile:array<string,mixed>,credentials:list<array<string,mixed>>}|null  $prepared
     */
    public function record(GameEvent $event, GameEventEntry $entry, Pet $pet, ?array $prepared): void
    {
        $won = $entry->rank === 1 && ($entry->result['qualified'] ?? false);
        $record = $pet->sportRecords->firstWhere('discipline', $event->discipline)
            ?? new PetSportRecord(['pet_id' => $pet->id, 'discipline' => $event->discipline, 'starts' => 0, 'wins' => 0, 'experience' => 0]);
        $record->starts++;
        $record->wins += (int) $won;
        $balance = config('game-events.career');
        $earned = ($entry->result['eliminated'] ?? false) ? $balance['eliminated_experience'] : ($won ? $balance['win_experience'] : $balance['finish_experience']);
        $record->experience = min($balance['experience_cap'], $record->experience + $earned);
        if (in_array($event->discipline, ['couple', 'breeders'], true)) {
            $record->save();
            $pet->unsetRelation('sportRecords');

            return;
        }
        if ($prepared === null) {
            throw new \LogicException('Missing career data for an individual event entrant.');
        }
        $profile = $prepared['profile'];
        $credentials = $prepared['credentials'];
        $policy = (int) (EventRegulationData::rules($event)['version'] ?? 1);
        $record->regulatory_progress = $this->rules->progression($event->discipline, $profile, $credentials);
        $record->save();
        $held = [];
        foreach ($pet->titles as $championship) {
            $held[$championship->discipline][] = $championship->code;
        }
        $disciplines = $event->discipline === 'conformation' ? ['conformation', 'agility'] : [$event->discipline];
        foreach ($disciplines as $discipline) {
            do {
                $credentials ??= $this->credentialsByPet([$pet->id], $event)[$pet->id] ?? [];
                $profile['championships'] = $held[$discipline] ?? [];
                $awards = $this->championships($discipline, $profile, $credentials, $event->ends_at->getTimestamp(), $policy);
                $created = false;
                foreach ($awards as $award) {
                    $title = $this->titles->record($event, $entry, $pet, $award, $discipline);
                    if ($title->wasRecentlyCreated && $title->kind === 'championship') {
                        $held[$discipline][] = $title->code;
                    }
                    $credentials = null;
                    $created = $created || $title->wasRecentlyCreated;
                }
            } while (RegulatedEventRules::usesExpandedRegulation($policy) && $created);
        }
        $pet->unsetRelation('sportRecords');
        $pet->unsetRelation('titles');
    }

    /**
     * @param  array<int,int>  $petIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function credentialsByPet(array $petIds, GameEvent $event): array
    {
        $policy = (int) (EventRegulationData::rules($event)['version'] ?? 1);
        $titles = PetTitle::query()->whereIn('pet_id', $petIds)->whereIn('regulation_version', RegulatedEventRules::credentialVersions($policy))
            ->where('awarded_at', '<=', $event->ends_at)->whereIn('kind', ['certificate', 'qualification', 'comparison', 'championship'])
            ->with('consumptions')->orderByDesc('awarded_at')->orderByDesc('id')->get();
        $credentials = [];
        foreach ($titles as $title) {
            $credentials[$title->pet_id][] = EventTitleCredentialData::fromTitle($title);
        }

        return $credentials;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    private function championships(string $discipline, array $profile, array $credentials, int $at, int $policy): array
    {
        if (! RegulatedEventRules::usesExpandedRegulation($policy)) {
            return $this->rules->calculate($discipline, $profile, $credentials, $at);
        }
        if ($discipline === 'conformation') {
            return $this->specialShows->calculate($profile, $credentials, $at);
        }

        return [...$this->regionalSports->calculate($discipline, $profile, $credentials, $at),
            ...array_values(array_filter($this->rules->calculate($discipline, $profile, $credentials, $at), static fn (array $award): bool => $award['code'] === 'CIAG'))];
    }
}
