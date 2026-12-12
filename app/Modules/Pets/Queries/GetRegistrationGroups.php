<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Lang;

/**
 * @phpstan-import-type Origin from GetPetBreedingOrigin
 * @phpstan-import-type Eligibility from GetShowGroup
 *
 * @phpstan-type GroupRegistration array{eligibility:array<int,Eligibility>,candidates:array<int,Pet>,byBreed:array<int,array<int,Pet>>,origins:array<int,Origin>,saved:array<int,list<int>>}
 */
final class GetRegistrationGroups
{
    public function __construct(
        private GetProgenyRing $progeny,
        private GetShowGroup $groups,
        private GetPetBreedingOrigin $origins,
    ) {}

    /**
     * @param  Collection<int, Pet>  $pets
     * @return array<int, array<string, mixed>>
     */
    public function handle(User $user, ?GameEvent $event, Collection $pets, string $locale): array
    {
        if ($pets->isEmpty()) {
            return [];
        }

        if ($event === null || $event->discipline === GameEventDiscipline::Progeny->value) {
            return $this->offspring($event, $pets, $locale);
        }
        if (! $event->isGroupRing()) {
            return [];
        }

        $ids = array_values($pets->map(static fn (Pet $pet): int => $pet->id)->all());
        $data = $this->groupRegistrationData($user, $event, $ids, array_values($pets->pluck('dog_id')->unique()->all()));
        $groups = [];
        foreach ($pets as $pet) {
            $groups[$pet->id] = [
                'kennelName' => $data['origins'][$pet->id]['kennel_name'] ?? null,
                'groupEligibility' => $this->groupEligibility($event, $data['eligibility'][$pet->id] ?? null, $locale,
                    $event->discipline === 'breeders' && ! isset($data['origins'][$pet->id]) ? 'events.errors.kennel_origin' : null),
                'groupMembers' => $this->groupCandidates($event, $pet, $data, $locale),
            ];
        }

        return $groups;
    }

    /**
     * @param  Collection<int, Pet>  $pets
     * @return array<int, array<string, mixed>>
     */
    private function offspring(?GameEvent $event, Collection $pets, string $locale): array
    {
        $parents = $pets->keyBy('id');
        $ids = $parents->modelKeys();
        $children = Pet::query()->where(fn (Builder $query) => $query->whereIn('father_id', $ids)->orWhereIn('mother_id', $ids))
            ->select(['id', 'dog_id', 'father_id', 'mother_id', 'name', 'exterior'])
            ->withCount('titles')->orderBy('id')->get();
        $members = $event !== null && $event->isProgenyRing()
            ? $this->groups->previewMembers($event, $this->progeny->entries($event, [...$ids, ...$children->modelKeys()])) : null;

        $groups = [];
        if ($event !== null && $members !== null) {
            foreach ($parents as $parent) {
                $groups[$parent->id]['progenyEligibility'] = $this->groupEligibility($event, $members[$parent->id] ?? null, $locale);
            }
        }
        foreach ($children as $child) {
            $details = [
                'id' => $child->id, 'name' => $child->name, 'exterior' => $child->exterior,
                'titlesCount' => (int) $child->getAttribute('titles_count'),
                ...($event !== null && $members !== null ? $this->groupEligibility($event, $members[$child->id] ?? null, $locale) : []),
            ];
            foreach (array_unique([$child->father_id, $child->mother_id]) as $parentId) {
                if ($parentId !== null && $parents->get($parentId)?->dog_id === $child->dog_id) {
                    $groups[$parentId]['offspring'][] = $details;
                }
            }
        }

        return $groups;
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $breedIds
     * @return GroupRegistration
     */
    private function groupRegistrationData(User $user, GameEvent $event, array $ids, array $breedIds): array
    {
        $saved = [];
        foreach ($event->entries()->where('user_id', $user->id)->whereIn('pet_id', $ids)->orderBy('id')->get(['pet_id', 'plan']) as $entry) {
            $memberIds = $entry->plan['member_ids'] ?? [];
            if ($entry->pet_id !== null && is_array($memberIds)) {
                $saved[$entry->pet_id] = array_values(array_filter($memberIds, static fn (mixed $id): bool => is_int($id)));
            }
        }
        $savedIds = array_values(array_unique(array_merge(...array_values($saved))));
        $source = $this->groups->source($event);
        $sourceIds = $source?->entries()->where('is_npc', false)
            ->whereHas('pet', fn (Builder $pets) => $pets->whereIn('dog_id', $breedIds))->pluck('pet_id')->all() ?? [];
        /** @var Collection<int,GameEventEntry> $entries */
        $entries = $source === null ? new Collection : $this->groups->entries($event, array_values(array_unique([...$ids, ...$sourceIds, ...$savedIds])));
        $entries->load('pet.user:id,username');
        $candidates = [];
        foreach ($entries as $entry) {
            if ($entry->pet !== null) {
                $candidates[$entry->pet->id] = $entry->pet;
            }
        }
        foreach (Pet::query()->whereIn('id', array_diff($savedIds, array_keys($candidates)))->with('user:id,username')->get() as $pet) {
            $candidates[$pet->id] = $pet;
        }
        $byBreed = [];
        foreach ($candidates as $candidate) {
            $byBreed[$candidate->dog_id][$candidate->id] = $candidate;
        }

        return ['eligibility' => $this->groups->previewMembers($event, $entries), 'candidates' => $candidates, 'byBreed' => $byBreed, 'saved' => $saved,
            'origins' => $event->discipline === 'breeders' ? $this->origins->forPets(array_values(array_unique([...$ids, ...array_keys($candidates)]))) : []];
    }

    /**
     * @param  Eligibility|null  $data
     * @return array{eligible:bool,reason:?string,grade:?string,gradeLabel:?string,pending:bool,showEntryId:?int}
     */
    private function groupEligibility(GameEvent $event, ?array $data, string $locale, ?string $reason = null): array
    {
        $data ??= $this->groups->member($event, null);
        $reason ??= $data['reason'];

        return [...$data, 'eligible' => $reason === null, 'reason' => $reason === null ? null : Lang::string($reason, [], $locale),
            'gradeLabel' => $data['grade'] === null ? null : Lang::string('events.grades.'.$data['grade'], [], $locale)];
    }

    /**
     * @param  GroupRegistration  $data
     * @return list<array<string,mixed>>
     */
    private function groupCandidates(GameEvent $event, Pet $anchor, array $data, string $locale): array
    {
        $savedIds = $data['saved'][$anchor->id] ?? [];
        $members = [];
        $candidates = $data['byBreed'][$anchor->dog_id] ?? [];
        foreach ($savedIds as $id) {
            if (isset($data['candidates'][$id])) {
                $candidates[$id] = $data['candidates'][$id];
            }
        }
        ksort($candidates);
        foreach ($candidates as $candidate) {
            $reason = $this->groups->candidateReason($event, $anchor, $candidate, $data['origins']);
            if ($reason !== null && ! in_array($candidate->id, $savedIds, true)) {
                continue;
            }
            $members[] = ['id' => $candidate->id, 'name' => $candidate->name, 'sex' => $candidate->sex->value,
                'ownerName' => $candidate->user?->username, 'kennelName' => $data['origins'][$candidate->id]['kennel_name'] ?? null,
                ...$this->groupEligibility($event, $data['eligibility'][$candidate->id] ?? null, $locale, $reason)];
        }
        foreach (array_diff($savedIds, array_keys($data['candidates'])) as $missingId) {
            $members[] = ['id' => $missingId, 'name' => '#'.$missingId, 'eligible' => false,
                'reason' => __('events.errors.group_entry', [], $locale), 'grade' => null, 'gradeLabel' => null, 'pending' => false, 'showEntryId' => null];
        }

        return $members;
    }
}
