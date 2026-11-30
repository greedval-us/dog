<?php

use App\Models\CurrencyTransaction;
use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\PetSportRecord;
use App\Models\PetTitle;
use App\Models\PetTitleConsumption;
use App\Models\PlayerAchievement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** @return array<string, mixed> */
function regulatedEventBenchmarkState(GameEvent $event): array
{
    $entries = $event->entries()->orderBy('id')->get();
    $ownerIds = $entries->pluck('user_id')->filter()->all();
    $petIds = $entries->pluck('pet_id')->filter()->all();
    $titles = PetTitle::query()->whereIn('pet_id', $petIds)->orderBy('id')->get();
    // UUID notification identities are intentionally omitted; content and multiplicity remain observable.
    $notifications = DB::table('notifications')->where('notifiable_type', User::class)
        ->whereIn('notifiable_id', $ownerIds)->get(['notifiable_id', 'type', 'data', 'read_at', 'created_at'])
        ->map(static fn (object $row): array => [...(array) $row, 'data' => json_decode($row->data, true, flags: JSON_THROW_ON_ERROR)])
        ->sortBy(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR))->values()->all();

    return [
        'event' => $event->fresh()->only(['id', 'status', 'settled_at']),
        'entries' => $entries->map->only(['id', 'user_id', 'pet_id', 'status', 'operation_token', 'division',
            'plan', 'snapshot', 'result', 'rank', 'prize', 'experience_awarded', 'completed_at'])->all(),
        'owners' => User::query()->whereIn('id', $ownerIds)->orderBy('id')->get(['id', 'coins', 'gems', 'experience', 'level',
            'pet_statistics', 'competition_wins', 'exhibition_wins', 'walks_count', 'trainings_count', 'active_days', 'last_pet_action_at'])->toArray(),
        'pets' => Pet::query()->whereIn('id', $petIds)->orderBy('id')->get(['id', 'user_id', 'energy', 'activity',
            'activity_token', 'activity_started_at', 'activity_ends_at', 'last_activity_at'])->toArray(),
        'wallet' => CurrencyTransaction::query()->whereIn('user_id', $ownerIds)->orderBy('id')
            ->get(['user_id', 'currency', 'amount', 'balance_before', 'balance_after', 'operation_key', 'reason'])->toArray(),
        'career' => PetSportRecord::query()->whereIn('pet_id', $petIds)->orderBy('pet_id')->orderBy('discipline')
            ->get(['pet_id', 'discipline', 'starts', 'wins', 'experience', 'tier', 'regulatory_progress'])->toArray(),
        'titles' => $titles->makeHidden(['created_at', 'updated_at'])->toArray(),
        'consumptions' => PetTitleConsumption::query()->whereIn('championship_title_id', $titles->modelKeys())
            ->orderBy('championship_title_id')->orderBy('credential_title_id')->orderBy('purpose')
            ->get(['championship_title_id', 'credential_title_id', 'purpose'])->toArray(),
        'achievements' => PlayerAchievement::query()->whereIn('user_id', $ownerIds)->orderBy('user_id')->orderBy('achievement_id')
            ->get(['user_id', 'achievement_id', 'progress', 'unlocked_at'])->toArray(),
        'notifications' => $notifications,
    ];
}
