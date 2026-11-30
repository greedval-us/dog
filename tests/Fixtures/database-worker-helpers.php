<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/** @param array<string, mixed> $operation */
function startDatabaseWorker(array $operation): Process
{
    $process = new Process([
        PHP_BINARY,
        ...(PHP_OS_FAMILY === 'Windows' && ! extension_loaded('pdo_pgsql') ? ['-d', 'extension=pdo_pgsql'] : []),
        base_path('tests/Fixtures/database-worker.php'),
    ], base_path(), ['APP_ENV' => 'testing']);
    $process->setInput(json_encode([
        'connection' => config('database.connections.pgsql'),
        'storage' => Storage::disk('local')->path(''),
        ...$operation,
    ], JSON_THROW_ON_ERROR));
    $process->setTimeout(20);
    $process->start();

    return $process;
}

/** @param list<string> $names */
function waitForDatabaseLocks(array $names): void
{
    $deadline = microtime(true) + 10;

    do {
        DB::select('SELECT pg_stat_clear_snapshot()');
        $waiting = DB::table('pg_stat_activity')->whereIn('application_name', $names)->where('wait_event_type', 'Lock')->count();
        if ($waiting === count($names)) {
            return;
        }

        usleep(10000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Concurrent workers did not reach the expected row locks.');
}
