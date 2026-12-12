<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class GetPendingEventRegistrations
{
    public function handle(User $owner, CarbonImmutable $at): bool
    {
        return $this->due(GameEvent::query(), $at)
            ->whereHas('entries', fn (Builder $entries): Builder => $entries->where('status', 'registered')->involvingOwner($owner->id))->exists();
    }

    /**
     * Older rings may lack a freeze time. Their linked show's end is the earliest possible deadline.
     *
     * @param  Builder<GameEvent>  $query
     * @return Builder<GameEvent>
     */
    public function due(Builder $query, CarbonImmutable $at): Builder
    {
        $waitingForShow = GameEvent::query()->linkedShowFinals()
            ->where('game_events.status', 'registration')->where('game_events.closes_at', '<=', $at)
            ->where('calendar_shows.ends_at', '>', $at)->select('game_events.id');

        return $query->where('status', 'registration')->where('closes_at', '<=', $at)
            ->where(fn (Builder $ready) => $ready->whereNull('rules->group_freezes_at')
                ->orWhere('rules->group_freezes_at', '<=', $at->utc()->toIso8601String())
                ->orWhere('starts_at', '<=', $at))
            ->whereNotIn('id', $waitingForShow);
    }
}
