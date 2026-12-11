<?php

namespace App\Modules\Pets\Services\Events;

use App\Modules\Pets\Services\GameEventProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class GameEventMaintenance
{
    private const RECENT_RUN = 'game-events:recent-run';

    private const REQUESTED_AT = 'game-events:recovery-requested-at';

    public function __construct(private GameEventSchedule $schedule, private GameEventProcessor $processor) {}

    public static function needsRecovery(): bool
    {
        return ! Cache::has(self::RECENT_RUN);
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
            $processed = $this->processor->processDue($at, limit: $limit);
            if (($limit !== null && $processed > 0) || $this->processor->hasDueEvents($at)) {
                return;
            }

            if ($this->schedule->refreshUpcomingIfNeeded(incremental: $limit !== null)) {
                $this->markSuccessful(60);
            }
        });
    }

    private function markSuccessful(int $seconds): void
    {
        Cache::put(self::RECENT_RUN, true, $seconds);
        Cache::forget(self::REQUESTED_AT);
    }
}
