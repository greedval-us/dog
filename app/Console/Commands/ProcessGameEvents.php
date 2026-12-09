<?php

namespace App\Console\Commands;

use App\Modules\Pets\Services\GameEventProcessor;
use App\Modules\Pets\Services\GameEventSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ProcessGameEvents extends Command
{
    protected $signature = 'events:process {--scheduled : Refresh the calendar only when its date or inputs change}';

    protected $description = 'Generate upcoming dog events and freeze or settle due entries.';

    public function handle(GameEventSchedule $schedule, GameEventProcessor $processor): int
    {
        $scheduled = $this->option('scheduled');
        if (! $scheduled) {
            $schedule->ensureUpcoming();
        }
        $at = CarbonImmutable::now()->startOfSecond();
        $processed = 0;
        do {
            $processed += $processor->processDue($at);
        } while ($processor->hasDueEvents($at));
        if ($scheduled) {
            $schedule->refreshUpcomingIfNeeded();
        }
        $this->components->info('Processed '.$processed.' events.');

        return self::SUCCESS;
    }
}
