<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\Queries\GetGameEventParticipation;
use App\Modules\Pets\Queries\GetPetBreedingOrigin;
use App\Modules\Pets\Queries\GetShowGroup;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lives for one freeze attempt, under the event, owner and pet locks.
 *
 * @phpstan-import-type Origin from GetPetBreedingOrigin
 */
final class GroupRingField
{
    /** @var array<string,array<int,true>> */
    private array $compositions = [];

    /** @var array<int,array<string,mixed>> */
    private array $snapshots = [];

    /** @var array<string,true> */
    private array $reservations = [];

    /** @var array<int,GameEventEntry> */
    private array $individuals = [];

    /** @var array<int,string> */
    public readonly array $blockingReasons;

    /** @var array<int,Origin> */
    public readonly array $origins;

    /**
     * @param  Collection<int,GameEventEntry>  $entries
     * @param  Collection<int,Pet>  $pets
     */
    public function __construct(
        private readonly GameEvent $event,
        public readonly GameEvent $source,
        Collection $entries,
        private readonly Collection $pets,
        GetGameEventParticipation $participation,
        GetShowGroup $groups,
    ) {
        $memberIds = [];
        foreach ($entries as $entry) {
            if ($entry->is_npc) {
                continue;
            }
            $ids = EventRegulationData::memberIds($event, $entry->plan, $entry->pet_id);
            foreach ($ids as $id) {
                $memberIds[$id] = true;
            }
            if ($entry->pet_id !== null) {
                $this->compositions[self::key($ids)][$entry->pet_id] = true;
            }
            if ($entry->status === 'frozen') {
                $this->record($entry);
            }
        }
        $ids = array_keys($memberIds);
        $this->origins = $groups->origins($event, $ids);
        $this->blockingReasons = $ids === [] ? [] : $participation->petBlockingReasons($ids, $event);
        if ($ids === []) {
            return;
        }
        $pets->only($ids)->loadMissing(['dog', 'skills', 'sportRecords', 'activeDiseaseEpisodes']);
        foreach ($source->entries()->where('is_npc', false)->whereIn('pet_id', $ids)->orderBy('id')->get() as $entry) {
            $petId = $entry->pet_id;
            if ($petId !== null) {
                $entry->setRelation('pet', $pets->get($petId));
                $this->individuals[$petId] = $entry;
            }
        }
    }

    /** @param list<int> $ids */
    public function offspringCount(Pet $parent, array $ids): int
    {
        $count = 0;
        foreach ($ids as $id) {
            $child = $this->pets->get($id);
            if ($child !== null && $child->dog_id === $parent->dog_id && ($child->father_id === $parent->id || $child->mother_id === $parent->id)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int,GameEventEntry>
     */
    public function entries(array $ids): Collection
    {
        $entries = [];
        foreach ($ids as $id) {
            if (isset($this->individuals[$id])) {
                $entries[$id] = $this->individuals[$id];
            }
        }

        return (new Collection($entries))->sortBy('id');
    }

    /** @param list<int> $ids */
    public function duplicate(int $anchor, array $ids): bool
    {
        $anchors = $this->compositions[self::key($ids)] ?? [];

        return count($anchors) > (int) isset($anchors[$anchor]);
    }

    public function withdraw(GameEventEntry $entry): void
    {
        $key = self::key(EventRegulationData::memberIds($this->event, $entry->plan, $entry->pet_id));
        unset($this->compositions[$key][$entry->pet_id]);
    }

    public function record(GameEventEntry $entry): void
    {
        $this->reservations[$entry->operation_token] = true;
        foreach ($entry->snapshot['members'] ?? [] as $member) {
            $this->snapshots[$member['id']] ??= $member;
        }
    }

    public function reserved(Pet $pet): bool
    {
        return isset($this->reservations[$pet->activity_token]);
    }

    /** @return array<int,array<string,mixed>> */
    public function frozenMembers(): array
    {
        return $this->snapshots;
    }

    /** @param list<int> $ids */
    private static function key(array $ids): string
    {
        sort($ids, SORT_NUMERIC);

        return implode(',', $ids);
    }
}
