<?php

namespace App\Modules\Players\Services;

use App\Models\Achievement;
use App\Models\KennelPurchase;
use App\Models\PetCareAction;
use App\Models\PlayerAchievement;
use App\Models\User;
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
     * The progress transaction already holds the current owner row lock.
     *
     * @param  list<AchievementMetric>|null  $affectedMetrics
     */
    public function synchronizeLocked(User $owner, ?array $affectedMetrics, bool $notifyOnUnlock): void
    {
        $query = Achievement::query()->leftJoin('player_achievements as state', fn (JoinClause $join) => $join
            ->on('state.achievement_id', '=', 'achievements.id')->where('state.user_id', $owner->id))
            ->where('achievements.is_active', true)->whereNull('state.unlocked_at')->orderBy('achievements.id');
        if ($affectedMetrics !== null) {
            $query->whereIn('rules->metric', array_map(fn (AchievementMetric $metric): string => $metric->value, $affectedMetrics));
        }
        $pending = $query->get(['achievements.id', 'achievements.rules', 'achievements.name', 'state.progress as current_progress']);

        if ($pending->isEmpty()) {
            return;
        }

        $pendingMetrics = $pending->map(fn (Achievement $achievement): string => $achievement->rules['metric'])->unique()->all();
        $statistics = $owner->pet_statistics;
        $metrics = [
            'trainings' => $owner->trainings_count,
            'walks' => $owner->walks_count,
            'meals' => $statistics['care.meal'] ?? 0,
            'washes' => $statistics['care.wash'] ?? 0,
            'skills' => $statistics['skill_training'] ?? 0,
            'jobs' => $statistics['work'] ?? 0,
            'veterinary' => array_sum(array_filter($statistics, static fn (string $code): bool => str_starts_with($code, 'veterinary.'), ARRAY_FILTER_USE_KEY)),
            'active_days' => $owner->active_days,
            'competition_wins' => $owner->competition_wins,
            'exhibition_wins' => $owner->exhibition_wins,
        ];
        $gameMetrics = array_values(array_filter(array_map(AchievementMetric::tryFrom(...), $pendingMetrics),
            static fn (?AchievementMetric $metric): bool => $metric !== null && $metric->usesGameHistory()));
        if ($gameMetrics !== []) {
            $metrics = [...$metrics, ...$this->gameStatistics->handle($owner, $gameMetrics)->achievementMetrics()];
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
