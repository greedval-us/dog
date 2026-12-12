<?php

namespace App\Modules\Players\Services;

use App\Models\GameEventEntry;
use App\Models\User;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Players\Calculators\PlayerLevelRules;
use App\Modules\Players\Calculators\PlayerProgressRules;
use App\Modules\Players\DTO\EventAchievementData;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Enums\AchievementMetric;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Public cross-module operation for completed dog actions and lifetime player progress. */
final class PlayerProgress
{
    public function __construct(private PlayerAchievements $achievements, private RecordQuestEvent $journal) {}

    /** @param list<AchievementMetric>|null $affectedMetrics */
    public function refreshAchievements(User $user, ?array $affectedMetrics = null, bool $notifyOnUnlock = false): void
    {
        $this->achievements->synchronize($user, $affectedMetrics, $notifyOnUnlock);
    }

    /**
     * Call inside the gameplay transaction so the action, reward and counters commit together.
     * Build facts from the locked receipt supplied to the callback, never the caller's instance.
     *
     * @template TReceipt of Model
     *
     * @param  TReceipt  $receipt
     * @param  Closure(TReceipt): PlayerProgressFact  $facts
     */
    public function award(User $user, Model $receipt, Closure $facts, bool $onlyAffectedAchievements = true): int
    {
        if (! $receipt->exists) {
            throw new InvalidArgumentException('Player progress requires a saved action receipt.');
        }

        return DB::transaction(function () use ($user, $receipt, $facts, $onlyAffectedAchievements): int {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            $completed = $receipt->newQuery()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            $fact = $this->completedFact($owner, $completed, $facts);
            $metrics = $onlyAffectedAchievements ? PlayerProgressRules::affectedMetrics($fact) : null;

            return $this->awardLocked($owner, $receipt, $completed, $fact, $metrics);
        }, attempts: 3);
    }

    /**
     * Lock each settlement batch in a stable order, then award each saved receipt exactly once.
     *
     * @param  list<GameEventEntry>  $entries
     * @param  Closure(GameEventEntry): PlayerProgressFact  $facts
     */
    public function awardEventEntries(array $entries, Closure $facts): void
    {
        if ($entries === []) {
            return;
        }

        DB::transaction(function () use ($entries, $facts): void {
            $owners = User::query()->with('telegramAccount:id,user_id')->whereKey(array_unique(array_column($entries, 'user_id')))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $receipts = GameEventEntry::query()->whereKey(array_column($entries, 'id'))
                ->where('status', 'completed')->where('is_npc', false)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $awards = [];
            $metricsByOwner = [];
            foreach ($entries as $entry) {
                $owner = $owners->get($entry->user_id);
                $completed = $receipts->get($entry->id);
                if (! $entry->exists || $owner === null || $completed === null) {
                    throw new InvalidArgumentException('Player progress requires a saved, completed human event entry.');
                }
                $fact = $this->completedFact($owner, $completed, $facts);
                if ($completed->experience_awarded !== null) {
                    continue;
                }

                $metrics = PlayerProgressRules::affectedMetrics($fact);
                $awards[] = ['owner' => $owner, 'receipt' => $entry, 'completed' => $completed, 'fact' => $fact, 'metrics' => $metrics];
                foreach ($metrics as $metric) {
                    $metricsByOwner[$owner->id][$metric->value] = $metric;
                }
            }

            $batch = count($awards) > 1 ? $this->achievements->prepareEventBatch($metricsByOwner) : [];
            foreach ($awards as $award) {
                $id = $award['owner']->id;
                $prepared = $batch[$id] ?? null;
                $this->awardLocked(...$award, prepared: $prepared);
                if ($prepared !== null) {
                    $batch[$id] = $prepared->historyOnly();
                }
            }
        }, attempts: 3);
    }

    /**
     * @template TReceipt of Model
     *
     * @param  TReceipt  $completed
     * @param  Closure(TReceipt): PlayerProgressFact  $facts
     */
    private function completedFact(User $owner, Model $completed, Closure $facts): PlayerProgressFact
    {
        if ($completed->getAttribute('user_id') !== $owner->id) {
            throw new InvalidArgumentException('Player progress requires a completed action owned by the player.');
        }
        $fact = $facts($completed);
        if ($fact->completedAt === null) {
            throw new InvalidArgumentException('Player progress requires a completed action owned by the player.');
        }

        if (! array_key_exists('experience_awarded', $completed->getAttributes())) {
            throw new InvalidArgumentException('Player progress requires a durable experience receipt marker.');
        }

        return $fact;
    }

    /** @param list<AchievementMetric>|null $metrics */
    private function awardLocked(User $owner, Model $receipt, Model $completed, PlayerProgressFact $fact, ?array $metrics, ?EventAchievementData $prepared = null): int
    {
        $awarded = $completed->getAttribute('experience_awarded');
        if ($awarded !== null) {
            return $awarded;
        }

        $experience = $this->reward($fact->code);
        $this->recordProgress($owner, $fact, $experience);
        $completed->forceFill(['experience_awarded' => $experience])->save();
        $receipt->setAttribute('experience_awarded', $experience);

        $this->achievements->synchronizeLocked($owner, $metrics, notifyOnUnlock: true, prepared: $prepared);
        $questEvent = PlayerProgressRules::questEvent($fact->code);
        if ($questEvent !== null) {
            $this->journal->record($owner, $questEvent);
        }

        return $experience;
    }

    private function reward(string $code): int
    {
        $rewards = config('player-progress.rewards', []);
        $experience = $rewards[$code] ?? config('player-progress.default_experience', 10);

        if (! is_int($experience) || $experience < 0) {
            throw new InvalidArgumentException('Player experience rewards must be non-negative integers.');
        }

        return $experience;
    }

    private function recordProgress(User $owner, PlayerProgressFact $fact, int $experience): void
    {
        $code = $fact->code;
        $totalExperience = (string) BigInteger::of($owner->experience)->plus($experience);
        $progress = PlayerLevelRules::progress($totalExperience);
        $statistics = $owner->pet_statistics;
        $statistics[$code] = ($statistics[$code] ?? 0) + 1;
        $awardedAt = CarbonImmutable::now();
        $dayTimezone = config('doglive.work_timezone');

        $owner->forceFill([
            'experience' => $totalExperience,
            'level' => $progress['level'],
            'pet_statistics' => $statistics,
            'walks_count' => $owner->walks_count + (int) $fact->walk,
            'trainings_count' => $owner->trainings_count + (int) $fact->training,
            'competition_wins' => $owner->competition_wins + (int) $fact->competitionWin,
            'exhibition_wins' => $owner->exhibition_wins + (int) $fact->exhibitionWin,
            'active_days' => $owner->active_days + (int) ($owner->last_pet_action_at?->setTimezone($dayTimezone)->toDateString() !== $awardedAt->setTimezone($dayTimezone)->toDateString()),
            'last_pet_action_at' => $awardedAt,
        ])->save();
    }
}
