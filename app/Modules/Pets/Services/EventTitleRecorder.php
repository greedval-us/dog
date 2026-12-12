<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetTitle;
use App\Models\PetTitleConsumption;
use App\Modules\Pets\DTO\EventRegulationData;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

final class EventTitleRecorder
{
    private const int AWARD_BATCH_SIZE = 250;

    /**
     * Keep award order under the event and pet locks. Ordinary awards have a unique
     * entry/code/scope key. Championships can also require proof from earlier awards.
     *
     * @param  Collection<int,GameEventEntry>  $entries
     * @param  Collection<int,Pet>  $pets
     * @param  list<array<string,mixed>>  $awards
     */
    public function recordEventAwards(GameEvent $event, Collection $entries, Collection $pets, array $awards): void
    {
        $batch = [];
        foreach ($awards as $award) {
            $entry = $entries->get($award['entry_id']);
            if ($entry === null || $entry->is_npc || $entry->pet_id === null || ($pet = $pets->get($entry->pet_id)) === null) {
                continue;
            }
            $championship = $award['kind'] === 'championship';
            if ($batch !== [] && ($championship || count($batch) >= self::AWARD_BATCH_SIZE)) {
                PetTitle::query()->fillAndInsertOrIgnore($batch);
                $batch = [];
            }
            if ($championship) {
                $this->record($event, $entry, $pet, $award);
            } else {
                $batch[] = $this->attributes($event, $entry, $pet, $award, $event->discipline);
            }
        }
        if ($batch !== []) {
            PetTitle::query()->fillAndInsertOrIgnore($batch);
        }
    }

    /**
     * The caller owns the event transaction and holds the pet lock.
     *
     * @param  array<string,mixed>  $award
     */
    public function record(GameEvent $event, GameEventEntry $entry, Pet $pet, array $award, ?string $discipline = null): PetTitle
    {
        $discipline ??= $event->discipline;
        $kind = $award['kind'];
        $scope = $award['scope_key'] ?? '';
        $identity = $kind === 'championship' && ! in_array($award['code'], ['SPORT_CH_RUS', 'SPORT_CUP_RUS', 'SPORT_CH_RKF', 'SPORT_BREED_RKF'], true)
            ? ['pet_id' => $pet->id, 'discipline' => $discipline, 'code' => $award['code'], 'kind' => $kind, 'scope_key' => $scope]
            : ['game_event_entry_id' => $entry->id, 'code' => $award['code']];
        $title = PetTitle::query()->firstOrCreate($identity, $this->attributes($event, $entry, $pet, $award, $discipline));
        if ($kind === 'championship') {
            $this->consumeProof($event, $pet, $title);
        }

        return $title;
    }

    /**
     * @param  array<string,mixed>  $award
     * @return array<string,mixed>
     */
    private function attributes(GameEvent $event, GameEventEntry $entry, Pet $pet, array $award, string $discipline): array
    {
        $regulation = EventRegulationData::rules($event);

        return [
            'pet_id' => $pet->id, 'game_event_entry_id' => $entry->id, 'game_event_id' => $event->id,
            'discipline' => $discipline, 'frequency' => $event->frequency, 'kind' => $award['kind'],
            'code' => $award['code'], 'scope_key' => $award['scope_key'] ?? '',
            'details' => [
                ...$regulation,
                'classKey' => $entry->plan['exhibition_class'] ?? $entry->plan['sport_class'] ?? null,
                'program' => $entry->plan['program'] ?? null, 'odor' => $entry->plan['test_type'] ?? null,
                'heightCategory' => $entry->snapshot['profile']['height_category'] ?? null,
                'race_category' => $entry->snapshot['profile']['race_category'] ?? null,
                ...($award['details'] ?? []),
            ],
            'regulation_version' => (string) ($regulation['version'] ?? 1),
            'breed_id' => $pet->dog_id, 'sex' => $entry->snapshot['sex'] ?? $pet->sex->value,
            'age_months' => $entry->snapshot['age_months'] ?? null, 'rank' => $entry->rank,
            'class_key' => $discipline === $event->discipline ? ($entry->plan['exhibition_class'] ?? $entry->plan['sport_class'] ?? null) : null,
            'awarded_at' => $event->ends_at,
        ];
    }

    private function consumeProof(GameEvent $event, Pet $pet, PetTitle $title): void
    {
        $proof = $title->details['credential_title_ids'] ?? [];
        $purpose = $title->details['proof_purpose'] ?? null;
        if (is_array($proof) && $proof !== [] && is_string($purpose) && $purpose !== '') {
            $credentials = PetTitle::query()->where('pet_id', $pet->id)->whereIn('id', $proof)->where('awarded_at', '<=', $event->ends_at)->get();
            if ($credentials->count() !== count(array_unique($proof)) || $credentials->contains('id', $title->id)) {
                throw new LogicException('Championship proof must refer to the dog’s existing documents.');
            }
            foreach ($credentials as $credential) {
                $usage = PetTitleConsumption::query()->firstOrCreate(['credential_title_id' => $credential->id, 'purpose' => $purpose], ['championship_title_id' => $title->id]);
                if ($usage->championship_title_id !== $title->id) {
                    throw new LogicException('A document cannot be exchanged twice for the same purpose.');
                }
            }
        }

    }
}
