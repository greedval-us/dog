<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Modules\Pets\Calculators\ShowGroupRules;
use App\Modules\Pets\DTO\EventRegulationData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * @phpstan-import-type Origin from GetPetBreedingOrigin
 *
 * @phpstan-type Eligibility array{eligible:bool,reason:?string,grade:?string,pending:bool,showEntryId:?int}
 */
final class GetShowGroup
{
    public function __construct(private GetProgenyRing $progeny, private GetPetBreedingOrigin $origins, private ShowGroupRules $rules) {}

    public function source(GameEvent $event): ?GameEvent
    {
        return $this->progeny->source($event);
    }

    public function freezeAt(GameEvent $event, ?GameEvent $source = null): CarbonImmutable
    {
        $source ??= $this->source($event);
        if ($source === null) {
            return $event->closes_at;
        }
        if (EventRegulationData::isProgenyRing($event)) {
            return $source->ends_at;
        }

        $saved = $event->rules['group_freezes_at'] ?? null;

        return is_string($saved) ? CarbonImmutable::parse($saved)->max($source->ends_at)->min($event->starts_at) : $source->ends_at;
    }

    /** @param list<int> $ids
     * @return Collection<int,GameEventEntry>
     */
    public function entries(GameEvent $event, array $ids): Collection
    {
        return $this->progeny->entries($event, $ids);
    }

    public function reservedHere(GameEvent $event, Pet $pet): bool
    {
        return $this->progeny->reservedHere($event, $pet);
    }

    /** @return array<int,array<string,mixed>> */
    public function frozenMembers(GameEvent $event): array
    {
        return $this->progeny->frozenMembers($event);
    }

    /**
     * @param  Collection<int,GameEventEntry>  $entries
     * @return array<string, int>
     */
    public function reservedTokens(GameEvent $event, Collection $entries): array
    {
        $tokens = $entries->pluck('pet.activity_token')->filter(static fn (?string $token): bool => $token !== null)->unique()->values();

        return $tokens->isEmpty() ? [] : $event->entries()->where('status', 'frozen')
            ->whereIn('operation_token', $tokens)->pluck('operation_token')->flip()->all();
    }

    /**
     * @param  Collection<int,GameEventEntry>  $entries
     * @return array<int,Eligibility>
     */
    public function previewMembers(GameEvent $event, Collection $entries): array
    {
        $reserved = $this->reservedTokens($event, $entries);
        $at = CarbonImmutable::now();
        $members = [];
        foreach ($entries as $petId => $entry) {
            $members[$petId] = $this->member($event, $entry, at: $at, reservedHere: isset($reserved[$entry->pet?->activity_token]));
        }

        return $members;
    }

    /** @return Eligibility */
    public function member(GameEvent $event, ?GameEventEntry $entry, bool $final = false, ?CarbonImmutable $at = null, ?bool $reservedHere = null): array
    {
        $data = $this->progeny->member($event, $entry, $final, $at, $reservedHere);
        if (! EventRegulationData::isProgenyRing($event) && $data['reason'] !== null) {
            $data['reason'] = str_replace('events.errors.progeny_', 'events.errors.group_', $data['reason']);
        }

        return $data;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int,Origin>
     */
    public function origins(GameEvent $event, array $ids): array
    {
        return $event->discipline === 'breeders' ? $this->origins->forPets($ids) : [];
    }

    /**
     * @param  list<Pet>  $members
     * @param  array<int,Origin>|null  $origins
     */
    public function compositionReason(GameEvent $event, array $members, ?array $origins = null): ?string
    {
        $origins ??= $this->origins($event, array_map(static fn (Pet $pet): int => $pet->id, $members));

        return $this->rules->compositionReason($event->discipline, array_map(fn (Pet $pet): array => $this->identity($pet, $origins[$pet->id] ?? null), $members));
    }

    /** @param array<int,Origin> $origins */
    public function candidateReason(GameEvent $event, Pet $anchor, Pet $candidate, array $origins): ?string
    {
        return $this->rules->candidateReason($event->discipline, $this->identity($anchor, $origins[$anchor->id] ?? null), $this->identity($candidate, $origins[$candidate->id] ?? null));
    }

    /** @param Origin|null $origin
     * @return array{id:int,breed_id:int,sex:string,owner_id:?int,breeder_key:?string,kennel_key:?string}
     */
    private function identity(Pet $pet, ?array $origin): array
    {
        return ['id' => $pet->id, 'breed_id' => $pet->dog_id, 'sex' => $pet->sex->value, 'owner_id' => $pet->user_id,
            'breeder_key' => $origin['breeder_key'] ?? null, 'kennel_key' => $origin['kennel_key'] ?? null];
    }
}
