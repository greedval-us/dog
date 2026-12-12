<?php

namespace App\Modules\Players\Services;

use App\Models\Achievement;
use App\Models\KennelPurchase;
use App\Models\PetCareAction;
use App\Models\PlayerAchievement;
use App\Models\User;
use App\Modules\Players\Calculators\PlayerProgressRules;
use App\Modules\Players\DTO\EventAchievementData;
use App\Modules\Players\DTO\PlayerGameStatisticsData;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Queries\GetPlayerGameStatistics;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class PlayerAchievements
{
    public function __construct(private GetPlayerGameStatistics $gameStatistics, private PlayerNotifications $notifications) {}

    /**
     * Call within the gameplay transaction to preserve unlocks alongside their completed action.
     *
     * @param  list<AchievementMetric>|null  $affectedMetrics  Null preserves the complete backfill.
     */
    public function synchronize(User $user, ?array $affectedMetrics = null, bool $notifyOnUnlock = false): void
    {
        DB::transaction(function () use ($user, $affectedMetrics, $notifyOnUnlock): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->synchronizeLocked($owner, $affectedMetrics, $notifyOnUnlock);
        }, attempts: 3);
    }

    /**
     * Load only the first pending state for each locked player. A later entry for the same
     * player must see any achievements unlocked while processing their previous entry.
     *
     * @param  array<int, array<string, AchievementMetric>>  $metricsByOwner
     * @return array<int, EventAchievementData>
     */
    public function prepareEventBatch(array $metricsByOwner): array
    {
        $ownerIds = array_keys($metricsByOwner);
        $metrics = [];
        foreach ($metricsByOwner as $ownerMetrics) {
            $metrics += $ownerMetrics;
        }
        $pending = Achievement::query()->crossJoin('users as owners')
            ->leftJoin('player_achievements as state', fn (JoinClause $join) => $join
                ->on('state.achievement_id', '=', 'achievements.id')->on('state.user_id', '=', 'owners.id'))
            ->whereIn('owners.id', $ownerIds)->whereIn('achievements.rules->metric', array_keys($metrics))
            ->where('achievements.is_active', true)->whereNull('state.unlocked_at')->orderBy('achievements.id')
            ->get(['owners.id as owner_id', 'achievements.id', 'achievements.rules', 'achievements.name', 'state.progress as current_progress']);

        $byOwner = [];
        $historyIds = [];
        foreach ($pending as $achievement) {
            $id = (int) $achievement->getAttribute('owner_id');
            $metric = $metricsByOwner[$id][$achievement->rules['metric']] ?? null;
            if ($metric === null) {
                continue;
            }

            $byOwner[$id][] = $achievement;
            if (in_array($metric, AchievementMetric::EVENTS, true)) {
                $historyIds[$id] = $id;
            }
        }

        $totals = $this->gameStatistics->eventTotals(array_values($historyIds));
        $batch = [];
        foreach ($ownerIds as $ownerId) {
            $batch[$ownerId] = new EventAchievementData($byOwner[$ownerId] ?? [], $totals[$ownerId] ?? null);
        }

        return $batch;
    }

    /**
     * The progress transaction already holds the current owner row lock.
     *
     * @param  list<AchievementMetric>|null  $affectedMetrics
     */
    public function synchronizeLocked(User $owner, ?array $affectedMetrics, bool $notifyOnUnlock, ?EventAchievementData $prepared = null): void
    {
        if ($prepared?->pending !== null && $affectedMetrics !== null) {
            $codes = array_column($affectedMetrics, 'value');
            $pending = array_filter($prepared->pending, static fn (Achievement $achievement): bool => in_array($achievement->rules['metric'], $codes, true));
        } else {
            $pending = $this->pending($owner, $affectedMetrics);
        }

        if ($pending === []) {
            return;
        }

        $pendingMetrics = array_unique(array_map(static fn (Achievement $achievement): string => $achievement->rules['metric'], $pending));
        $metrics = $this->metrics($owner, $pendingMetrics, $prepared);
        $this->storeProgress($owner, $pending, $metrics, $notifyOnUnlock);
    }

    /**
     * @param  list<AchievementMetric>|null  $affectedMetrics
     * @return array<int, Achievement>
     */
    private function pending(User $owner, ?array $affectedMetrics): array
    {
        $query = Achievement::query()->leftJoin('player_achievements as state', fn (JoinClause $join) => $join
            ->on('state.achievement_id', '=', 'achievements.id')->where('state.user_id', $owner->id))
            ->where('achievements.is_active', true)->whereNull('state.unlocked_at')->orderBy('achievements.id');
        if ($affectedMetrics !== null) {
            $query->whereIn('rules->metric', array_column($affectedMetrics, 'value'));
        }

        return $query->get(['achievements.id', 'achievements.rules', 'achievements.name', 'state.progress as current_progress'])->all();
    }

    /**
     * @param  array<int, string>  $pendingMetrics
     * @return array<string, int>
     */
    private function metrics(User $owner, array $pendingMetrics, ?EventAchievementData $prepared): array
    {
        $statistics = $owner->pet_statistics;
        $metrics = [
            'trainings' => $owner->trainings_count,
            'walks' => $owner->walks_count,
            'meals' => $statistics['care.meal'] ?? 0,
            'washes' => $statistics['care.wash'] ?? 0,
            'skills' => $statistics['skill_training'] ?? 0,
            'jobs' => $statistics['work'] ?? 0,
            'veterinary' => PlayerProgressRules::veterinaryCount($statistics),
            'active_days' => $owner->active_days,
            'competition_wins' => $owner->competition_wins,
            'exhibition_wins' => $owner->exhibition_wins,
        ];
        $gameMetrics = array_values(array_filter(array_map(AchievementMetric::tryFrom(...), $pendingMetrics),
            static fn (?AchievementMetric $metric): bool => $metric !== null && $metric->usesGameHistory()));
        if ($gameMetrics !== []) {
            $history = $prepared?->totals === null
                ? $this->gameStatistics->handle($owner, $gameMetrics)
                : new PlayerGameStatisticsData(...$prepared->totals);
            $metrics = [...$metrics, ...$history->achievementMetrics()];
            $metrics['competition_wins'] = max($owner->competition_wins, $history->competitionWins);
            $metrics['exhibition_wins'] = max($owner->exhibition_wins, $history->exhibitionWins);
        }
        if (in_array('active_dogs', $pendingMetrics, true)) {
            $metrics['active_dogs'] = $owner->pets()->active()->count();
        }
        if (in_array('kennel_purchases', $pendingMetrics, true)) {
            $metrics['kennel_purchases'] = KennelPurchase::query()->where('user_id', $owner->id)->count();
        }
        if (in_array('first_dog', $pendingMetrics, true)) {
            $metrics['first_dog'] = (int) ($owner->starter_pet_claimed_at !== null
                || ($metrics['active_dogs'] ?? 0) > 0 || ($metrics['kennel_purchases'] ?? 0) > 0
                || $owner->pets()->exists() || KennelPurchase::query()->where('user_id', $owner->id)->exists());
        }

        return $metrics;
    }

    /**
     * @param  array<int, Achievement>  $pending
     * @param  array<string, int>  $metrics
     */
    private function storeProgress(User $owner, array $pending, array $metrics, bool $notifyOnUnlock): void
    {
        $updates = [];
        $unlockedNames = [];

        foreach ($pending as $achievement) {
            $currentProgress = (int) $achievement->getAttribute('current_progress');
            $metric = $achievement->rules['metric'];
            $target = $achievement->rules['target'];

            if ($target < 1) {
                continue;
            }

            if ($metric === 'daily_meals') {
                $metrics['daily_meals'] ??= $this->mostMealsInOneDay($owner);
            }

            if (! array_key_exists($metric, $metrics)) {
                continue;
            }

            $progress = min($target, max($currentProgress, $metrics[$metric]));

            if ($progress === 0 || ($currentProgress === $progress && $progress < $target)) {
                continue;
            }

            $unlockedAt = $progress >= $target ? now() : null;
            if ($notifyOnUnlock && $unlockedAt !== null) {
                $unlockedNames[] = $achievement->name;
            }
            $updates[] = [
                'user_id' => $owner->id,
                'achievement_id' => $achievement->id,
                'progress' => $progress,
                'unlocked_at' => $unlockedAt,
            ];
        }

        if ($updates !== []) {
            PlayerAchievement::query()->upsert($updates, ['user_id', 'achievement_id'], ['progress', 'unlocked_at', 'updated_at']);
            if ($unlockedNames !== []) {
                $owner->loadMissing('telegramAccount:id,user_id');
            }
            foreach ($unlockedNames as $name) {
                $this->notifications->achievementUnlocked($owner, $name);
            }
        }
    }

    private function mostMealsInOneDay(User $owner): int
    {
        $days = PetCareAction::query()
            ->where('user_id', $owner->id)
            ->where('group', 'feed')
            ->where('variant', 'meal')
            ->whereNotNull('pet_id')
            ->whereNotNull('completed_at')
            ->whereNull('cancelled_at')
            ->selectRaw('count(*) AS meals_count')
            ->groupBy('pet_id')
            ->groupByRaw("(completed_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date", [config('doglive.work_timezone')]);

        return (int) DB::query()->fromSub($days, 'daily_feeding')->max('meals_count');
    }
}
