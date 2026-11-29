<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * @phpstan-type Team array{id:int,ownerName:string|null,members:list<string>}
 * @phpstan-type ShowFinal array{id:int,discipline:string,startsAt:string,status:string,hasOwnEntry:bool,teams:list<Team>}
 */
final class GetCalendarShowFinals
{
    /**
     * @param  Collection<int,GameEvent>  $shows
     * @return array<int,list<ShowFinal>>
     */
    public function forShows(Collection $shows, User $user): array
    {
        $showIds = $shows->where('discipline', 'conformation')->pluck('id');
        if ($showIds->isEmpty()) {
            return [];
        }

        $rings = GameEvent::query()->linkedShowFinals()->whereIntegerInRaw('calendar_shows.id', $showIds)
            ->select(['game_events.id', 'game_events.discipline', 'game_events.starts_at', 'game_events.status', 'calendar_shows.id as source_id'])
            ->withExists(['entries as has_own_entry' => fn (Builder $entries) => $entries->where('user_id', $user->id)
                ->whereIn('status', ['registered', 'frozen', 'completed'])])
            ->orderBy('game_events.starts_at')->orderBy('game_events.id')->get();
        $confirmed = array_values($rings->whereIn('status', ['frozen', 'settled'])
            ->map(static fn (GameEvent $ring): int => $ring->id)->all());
        $teams = $confirmed === [] ? [] : $this->admittedTeams($confirmed);
        $finals = [];
        foreach ($rings as $ring) {
            $finals[(int) $ring->getAttribute('source_id')][] = [
                'id' => $ring->id, 'discipline' => $ring->discipline, 'startsAt' => $ring->starts_at->toIso8601String(),
                'status' => $ring->calendarStatus(), 'hasOwnEntry' => (bool) $ring->getAttribute('has_own_entry'),
                'teams' => $teams[$ring->id] ?? [],
            ];
        }

        return $finals;
    }

    /**
     * @param  list<int>  $ringIds
     * @return array<int,list<Team>>
     */
    private function admittedTeams(array $ringIds): array
    {
        $entries = GameEventEntry::query()->whereIntegerInRaw('game_event_id', $ringIds)
            ->whereIn('game_event_entries.status', ['frozen', 'completed'])
            ->leftJoin('users', 'users.id', '=', 'game_event_entries.user_id')
            ->select(['game_event_entries.id', 'game_event_id'])
            ->selectRaw("COALESCE(users.username, snapshot->>'owner_name') AS owner_name")
            ->selectRaw("jsonb_path_query_array(COALESCE(NULLIF((snapshot->'members')::jsonb, '[]'::jsonb), (result->'members')::jsonb, '[]'::jsonb), '$[*].name') AS member_names")
            ->withCasts(['member_names' => 'array'])->orderBy('game_event_entries.id')->get();

        $teams = [];
        foreach ($entries as $entry) {
            $teams[$entry->game_event_id][] = [
                'id' => $entry->id, 'ownerName' => $entry->getAttribute('owner_name'),
                'members' => array_values(array_filter($entry->getAttribute('member_names'), 'is_string')),
            ];
        }

        return $teams;
    }
}
