<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\User;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

final class GetCalendarEvents
{
    /**
     * @param  array<string,mixed>  $filters
     * @return Builder<GameEvent>
     */
    public function forPlayer(User $user, array $filters): Builder
    {
        $at = now()->toImmutable();
        $includeShows = ($filters['kind'] ?? null) !== 'competition';
        $finals = GameEvent::query()->linkedShowFinals();
        $query = GameEvent::query()->where(function (Builder $events) use ($user, $at, $includeShows, $finals): void {
            $events->where(fn (Builder $individual) => $this->visible($individual, $user, $at));
            if ($includeShows) {
                $visibleFinals = clone $finals;
                $this->visible($visibleFinals, $user, $at);
                $events->orWhereIn('id', $visibleFinals->select('calendar_shows.id'));
            }
        })->withCount(['entries' => fn (Builder $entries) => $entries->whereIn('status', ['registered', 'frozen', 'completed'])])
            ->with(['entries' => fn (Relation $entries) => $entries->where('user_id', $user->id)]);
        if ($includeShows) {
            $query->whereNotIn('id', (clone $finals)->select('game_events.id'));
        }
        if ($filters['mine'] ?? false) {
            $myEntries = fn (Builder $entries) => $entries->where('user_id', $user->id)->whereIn('status', ['registered', 'frozen', 'completed']);
            $query->where(function (Builder $events) use ($myEntries, $finals, $includeShows): void {
                $events->whereHas('entries', $myEntries);
                if ($includeShows) {
                    $events->orWhereIn('id', (clone $finals)->whereHas('entries', $myEntries)->select('calendar_shows.id'));
                }
            });
        }
        if (isset($filters['frequency'])) {
            $query->where('frequency', $filters['frequency']);
        }
        if (isset($filters['kind'])) {
            $disciplines = GameEventDiscipline::exhibitions();
            $includeShows ? $query->whereIn('discipline', $disciplines) : $query->whereNotIn('discipline', $disciplines);
        }

        return $query;
    }

    /** @param Builder<GameEvent> $events */
    private function visible(Builder $events, User $user, CarbonInterface $at): void
    {
        $own = fn (Builder $entries) => $entries->where('user_id', $user->id);
        $events->where(fn (Builder $dates) => $dates->where('game_events.ends_at', '>', $at)
            ->orWhere(fn (Builder $history) => $history->where('game_events.starts_at', '>=', $at->copy()->subDays(7))->whereHas('entries', $own)))
            ->where(fn (Builder $statuses) => $statuses->where('game_events.status', '!=', 'cancelled')->orWhereHas('entries', $own));
    }
}
