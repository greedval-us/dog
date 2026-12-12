<?php

namespace App\Modules\Pets\Services\Events;

use App\Modules\Pets\Services\GameEventProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class GameEventMaintenance
{
    public const string RECENT_RUN_KEY = 'game-events:recent-run';

    private const REQUESTED_AT = 'game-events:recovery-requested-at';

    private const LAST_FALLBACK = 'game-events:last-fallback';

    private const MAX_CATCH_UP = 64;

    private const CATCH_UP_INTERVAL_SECONDS = 300;

    public function __construct(private GameEventSchedule $schedule, private GameEventProcessor $processor) {}

    public static function needsRecovery(): bool
    {
        return ! Cache::has(self::RECENT_RUN_KEY);
    }

    public static function recoveryOverdue(): bool
    {
        $requestedAt = Cache::rememberForever(self::REQUESTED_AT, static fn (): int => now()->getTimestamp());

        return now()->getTimestamp() - $requestedAt >= 60;
    }

    public function run(bool $scheduled): int
    {
        if (! $scheduled) {
            $this->schedule->ensureUpcoming();
        }

        $processed = $this->processor->drainDue(CarbonImmutable::now()->startOfSecond());
        if ($scheduled) {
            $this->schedule->refreshUpcomingIfNeeded();
        }
        $this->markSuccessful(150);

        return $processed;
    }

    public function recover(?int $limit = null): void
    {
        Cache::lock('game-events:recovery', 120)->get(function () use ($limit): void {
            if (! self::needsRecovery()) {
                return;
            }

            $at = CarbonImmutable::now()->startOfSecond();
            $batch = $limit;
            if ($limit !== null) {
                $previous = Cache::get(self::LAST_FALLBACK);
                $elapsed = is_int($previous) ? max(0, $at->getTimestamp() - $previous) : 0;
                $batch = min(self::MAX_CATCH_UP, $limit + intdiv($elapsed, self::CATCH_UP_INTERVAL_SECONDS));
            }
            $processed = $this->processor->processDue($at, limit: $batch);
            if ($limit !== null) {
                Cache::forever(self::LAST_FALLBACK, $at->getTimestamp());
            }
            if ($limit !== null && $processed === $batch) {
                $this->schedule->advanceAfterDeadline();

                return;
            }
            if ($this->processor->hasDueEvents($at)) {
                return;
            }

            if ($this->schedule->refreshUpcomingIfNeeded(incremental: $limit !== null)) {
                $this->markSuccessful(60);
            }
        });
    }

    private function markSuccessful(int $seconds): void
    {
        Cache::put(self::RECENT_RUN_KEY, true, $seconds);
        Cache::forget(self::REQUESTED_AT);
        Cache::forget(self::LAST_FALLBACK);
    }
}
