<?php

namespace App\Jobs;

use App\Modules\Pets\Services\Events\GameEventMaintenance;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RecoverGameEvents implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 60;

    public int $tries = 2;

    public int $backoff = 15;

    public function handle(GameEventMaintenance $maintenance): void
    {
        $maintenance->recover();
    }
}
