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
        return GameEvent::query()->where('status', 'registration')->where('closes_at', '<=', $at)
            ->where(fn (Builder $ready) => $ready->whereNull('rules->group_freezes_at')->orWhere('rules->group_freezes_at', '<=', $at->utc()->toIso8601String()))
            ->whereHas('entries', fn (Builder $entries): Builder => $entries->where('status', 'registered')->involvingOwner($owner->id))->exists();
    }
}
