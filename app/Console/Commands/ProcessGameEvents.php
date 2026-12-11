<?php

namespace App\Console\Commands;

use App\Modules\Pets\Services\Events\GameEventMaintenance;
use Illuminate\Console\Command;

class ProcessGameEvents extends Command
{
    protected $signature = 'events:process {--scheduled : Refresh the calendar only when its date or inputs change}';

    protected $description = 'Generate upcoming dog events and freeze or settle due entries.';

    public function handle(GameEventMaintenance $maintenance): int
    {
        $processed = $maintenance->run((bool) $this->option('scheduled'));
        $this->components->info('Processed '.$processed.' events.');

        return self::SUCCESS;
    }
}
