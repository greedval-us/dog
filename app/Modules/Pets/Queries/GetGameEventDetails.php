<?php

namespace App\Modules\Pets\Queries;

use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Calculators\GameEventSimulator;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\DTO\GameEventDivisionData;
use App\Modules\Pets\DTO\GameEventSummaryData;
use App\Modules\Pets\DTO\PetTitleData;
use App\Modules\Pets\Generators\EventEntrantNames;
use Illuminate\Database\Eloquent\Relations\Relation;

final class GetGameEventDetails
{
    public function __construct(private GetShowGroup $groups) {}

    /** @return array{event:array<string, mixed>, entry:array<string, mixed>|null, ownEntries:list<array<string, mixed>>} */
    public function handle(User $user, GameEvent $event, string $locale, ?string $division = null, ?int $selectedPetId = null): array
    {
        $event->load(['entries' => fn (Relation $entries) => $entries->where('user_id', $user->id)->with(['pet.dog', 'user:id,username', 'titles'])->orderBy('id')]);
        $own = $event->entries->firstWhere('user_id', $user->id);
        if ($selectedPetId !== null && $event->entries->count() > 1) {
            $own = $event->entries->firstWhere('pet_id', $selectedPetId);
        }
        $groups = $event->entries()->whereIn('status', ['registered', 'frozen', 'completed'])
            ->select('division')->selectRaw('COUNT(*) AS entry_count')
            ->groupBy('division')->orderBy('division')->get()->sortBy('division', SORT_NATURAL)->values();
        $event->setAttribute('entries_count', $groups->sum('entry_count'));
        $divisionKeys = $groups->pluck('division');
        $activeDivision = $division !== null && $divisionKeys->contains($division) ? $division
            : ($own !== null && $divisionKeys->contains($own->division) ? $own->division : $divisionKeys->first());
        $entries = $activeDivision === null ? collect() : $event->entries()->where('division', $activeDivision)
            ->whereIn('status', ['registered', 'frozen', 'completed'])->with(['pet.dog', 'user:id,username', 'titles'])
            ->orderByRaw('rank IS NULL')->orderBy('rank')->orderBy('id')->get();
        $breedIds = $divisionKeys->map(fn (string $key): ?int => preg_match('/^[^:]+:breed-(\d+)/', $key, $match) === 1 ? (int) $match[1] : null)->filter();
        $breeds = Dog::query()->whereIn('id', $breedIds)->get()->keyBy('id');
        $breedFor = fn (string $key): ?Dog => preg_match('/^[^:]+:breed-(\d+)/', $key, $match) === 1 ? $breeds->get((int) $match[1]) : null;

        return [
            'event' => [
                ...GameEventSummaryData::fromEvent($event, $user),
                ...GameEventSummaryData::registrationRules($event),
                ...$this->linkedEvents($event),
                'entries' => array_values($entries->map(fn (GameEventEntry $entry): array => $this->entry($entry, $user, $locale, $event, $breedFor($entry->division)))->all()),
                'activeDivision' => $activeDivision,
                'divisions' => $groups->map(fn (GameEventEntry $group): array => [
                    'key' => $group->division, 'label' => GameEventDivisionData::label($group->division, $locale, $breedFor($group->division)),
                    'entryCount' => (int) $group->getAttribute('entry_count'),
                ])->all(),
            ],
            'entry' => $own === null ? null : $this->entry($own, $user, $locale, $event, $own->pet->dog ?? $breedFor($own->division)),
            'ownEntries' => array_values($event->entries->map(fn (GameEventEntry $entry): array => $this->entry($entry, $user, $locale, $event, $entry->pet->dog ?? $breedFor($entry->division)))->all()),
        ];
    }

    /** @return array<string, mixed> */
    private function linkedEvents(GameEvent $event): array
    {
        if ($event->isGroupRing()) {
            $show = $this->groups->source($event);

            return $show === null ? [] : ['linkedShow' => $this->linkedEvent($show)];
        }

        if ($event->discipline !== 'conformation') {
            return [];
        }

        $contests = GameEvent::query()->linkedShowFinals()->where('calendar_shows.id', $event->id)
            ->orderBy('game_events.starts_at')->orderBy('game_events.id')
            ->get(['game_events.id', 'game_events.discipline', 'game_events.starts_at', 'game_events.status']);
        $progeny = $contests->firstWhere('discipline', 'progeny');

        return [
            ...($progeny === null ? [] : ['progenyContest' => $this->linkedEvent($progeny)]),
            'groupContests' => $contests->map(fn (GameEvent $contest): array => [
                ...$this->linkedEvent($contest), 'discipline' => $contest->discipline,
            ])->all(),
        ];
    }

    /** @return array{id:int,name:string,startsAt:string,status:string} */
    private function linkedEvent(GameEvent $event): array
    {
        return [
            'id' => $event->id,
            'name' => __('events.disciplines.'.$event->discipline),
            'startsAt' => $event->starts_at->toIso8601String(),
            'status' => $event->status,
        ];
    }

    /** @return array<string, mixed> */
    private function entry(GameEventEntry $entry, User $user, string $locale, GameEvent $event, ?Dog $breed = null): array
    {
        $result = $entry->result;
        if ($result !== null && isset($result['stages'])) {
            $result['stages'] = array_map(fn (array $stage): array => [...$stage, 'reason' => __('events.notes.'.($stage['note'] ?? 'clean'), [], $locale)], $result['stages']);
            if (isset($result['members'])) {
                $result['members'] = array_map(static fn (array $member): array => [...$member, 'gradeLabel' => __('events.grades.'.$member['grade'], [], $locale)], $result['members']);
            }
            if (($result['version'] ?? null) === RegulatedEventSimulator::VERSION) {
                $grade = (string) ($result['grade'] ?? (($result['qualified'] ?? false) ? 'qualified' : 'not_qualified'));
                $qualified = (bool) ($result['qualified'] ?? false);
                if ($event->discipline === 'canicross' && ! ($result['eliminated'] ?? false)) {
                    $raceQualified = $result['race_qualified'] ?? null;
                    if ($raceQualified === null && $entry->titles->contains(static fn (PetTitle $title): bool => $title->code === 'RACE_QUALIFICATION'
                        && $title->kind === 'qualification' && $title->discipline === 'canicross')) {
                        $raceQualified = true;
                    }
                    $grade = $raceQualified === null ? 'finished' : ($raceQualified ? 'qualified' : 'not_qualified');
                    $qualified = $raceQualified === true;
                }
                $result['assessment'] = ['code' => $grade, 'label' => __('events.grades.'.$grade, [], $locale), 'qualified' => $qualified];
                $result['standings'] = array_map(fn (array $standing): array => [
                    ...$standing, 'label' => __('events.standings.'.(string) $standing['key'], [], $locale),
                ], $result['standings'] ?? []);
            }
        } elseif ($result !== null) {
            $result = ['version' => GameEventSimulator::VERSION, 'score' => 0, 'time' => 0, 'penalties' => 0, 'eliminated' => true, 'stages' => [], 'reason' => __($result['reason'] ?? 'events.errors.unavailable', [], $locale)];
        }

        if ($entry->is_npc) {
            $identity = isset($entry->snapshot['name'], $entry->snapshot['owner_name'])
                ? $entry->snapshot
                : EventEntrantNames::fromSeed('event:'.$entry->game_event_id, $entry->id);
            $name = $identity['name'];
            $owner = $identity['owner_name'];
            $awards = array_map(static fn (array $award): array => [
                ...$award, 'name' => __('events.regulated_awards.'.$award['code'], [], $locale),
                'discipline' => $event->discipline, 'frequency' => $event->frequency, 'awardedAt' => $event->ends_at->toIso8601String(),
            ], $result['ring_awards'] ?? []);
            unset($result['ring_awards']);
        } else {
            $name = $entry->snapshot['name'] ?? $entry->pet->name ?? __('events.unnamed_dog', [], $locale);
            $owner = $entry->user?->username;
            $awards = $entry->relationLoaded('titles') ? $entry->titles->map(fn ($title): array => PetTitleData::fromTitle($title, $locale))->values()->all() : [];
        }

        return [
            'id' => $entry->id, 'petId' => $entry->is_npc ? null : $entry->pet_id,
            'name' => $name, 'ownerName' => $owner,
            'division' => $entry->division, 'status' => $entry->status,
            'divisionLabel' => GameEventDivisionData::label($entry->division, $locale, $breed),
            'plan' => $entry->user_id === $user->id || $entry->status !== 'registered' ? $entry->plan : ['stages' => [], 'offspring_ids' => [], 'member_ids' => []],
            'gearIds' => $entry->user_id === $user->id ? $entry->gear_ids : [],
            'rank' => $entry->rank, 'prize' => $entry->prize, 'result' => $result,
            'awards' => $awards,
            'ageMonths' => $entry->snapshot['age_months'] ?? null,
        ];
    }
}
