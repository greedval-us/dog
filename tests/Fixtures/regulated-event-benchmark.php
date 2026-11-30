<?php

// Run from the checkout to measure, with an isolated dog_loadtest schema.
use App\Models\CurrencyTransaction;
use App\Models\Dog;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use App\Modules\Pets\Services\GameEventAdmission;
use App\Modules\Pets\Services\GameEventProcessor;
use Carbon\CarbonImmutable;
use Database\Seeders\AchievementSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

$schema = (string) getenv('DB_SCHEMA');
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_DATABASE') !== 'dog_loadtest' || ! preg_match('/^loadtest_[a-f0-9]{16}$/D', $schema)) {
    throw new RuntimeException('Use testing, PostgreSQL dog_loadtest and a new loadtest_<16 hex> schema.');
}
$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if ((string) config('database.connections.pgsql.url') !== '') {
    throw new RuntimeException('Refusing a configured PostgreSQL DB_URL for the benchmark.');
}
if (config('database.default') !== 'pgsql') {
    throw new RuntimeException('Refusing a non-PostgreSQL benchmark connection.');
}
$connection = DB::connection('pgsql');
if ($connection->getDriverName() !== 'pgsql' || $connection->getDatabaseName() !== 'dog_loadtest'
    || $connection->getConfig('search_path') !== $schema) {
    throw new RuntimeException('Refusing a non-isolated benchmark connection.');
}
$session = $connection->selectOne(
    "SELECT pg_catalog.current_database() AS database_name, pg_catalog.current_setting('search_path') AS search_path",
    useReadPdo: false,
);
if ($session?->database_name !== 'dog_loadtest' || ! in_array($session->search_path, [$schema, '"'.$schema.'"'], true)
    || $connection->table('pg_catalog.pg_namespace')->useWritePdo()->where('nspname', $schema)->exists()) {
    throw new RuntimeException('Refusing a non-isolated or already existing benchmark schema.');
}
require __DIR__.'/regulated-event-benchmark-state.php';
$calculation = null;
if (class_exists(RegulatedEventResults::class)) {
    $calculation = new class(app(RegulatedEventResults::class)) extends RegulatedEventResults
    {
        public float $elapsedMs = 0.0;

        /** @var list<int> */
        public array $transactionLevels = [];

        public function __construct(private RegulatedEventResults $actual) {}

        public function calculate(string $discipline, array $rules, string $seed, array $entries, bool $groupRing, int $showPlacements): RegulatedEventCalculation
        {
            $this->transactionLevels[] = DB::transactionLevel();
            $started = hrtime(true);
            try {
                return $this->actual->calculate($discipline, $rules, $seed, $entries, $groupRing, $showPlacements);
            } finally {
                $this->elapsedMs += (hrtime(true) - $started) / 1_000_000;
            }
        }
    };
    app()->instance(RegulatedEventResults::class, $calculation);
}
$connection->statement('CREATE SCHEMA "'.$schema.'"');
if (Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) !== 0) {
    throw new RuntimeException('Benchmark migrations failed.');
}
Artisan::call('db:seed', ['--class' => AchievementSeeder::class, '--force' => true, '--no-interaction' => true]);
DB::statement("SET lock_timeout = '5s'");
DB::statement("SET statement_timeout = '30s'");
DB::disableQueryLog();
$measuring = false;
$queries = 0;
$sqlMs = 0.0;
$transactionStarted = null;
$transactionMs = [];
DB::listen(function (QueryExecuted $query) use (&$measuring, &$queries, &$sqlMs): void {
    if ($measuring) {
        $queries++;
        $sqlMs += $query->time;
    }
});
Event::listen(TransactionBeginning::class, function (TransactionBeginning $event) use (&$measuring, &$transactionStarted): void {
    if ($measuring && $event->connection->transactionLevel() === 1) {
        $transactionStarted = hrtime(true);
    }
});
Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$measuring, &$transactionStarted, &$transactionMs): void {
    if ($measuring && $event->connection->transactionLevel() === 0 && $transactionStarted !== null) {
        $transactionMs[] = (hrtime(true) - $transactionStarted) / 1_000_000;
        $transactionStarted = null;
    }
});
$samples = [];
$case = 0;
foreach (['agility', 'nosework'] as $discipline) {
    foreach ([9, 24, 64] as $count) {
        foreach (range(1, 3) as $repeat) {
            fake()->seed(17000 + $case);
            $at = CarbonImmutable::parse('2026-10-20 12:00:00 UTC')->addDays($case++);
            Date::setTestNow($at);
            $breed = Dog::factory()->create();
            $classification = ['sport_class' => $discipline === 'agility' ? 'agility_1' : 'nw_3', 'program' => 'pr1'];
            $regulation = ['version' => 2, 'system' => 'rkf', 'rank' => 'qualifying', 'country' => 'RU',
                'region' => 'moscow', 'judgeId' => 'benchmark-judge', 'judgeName' => 'Benchmark judge',
                'format' => $discipline, 'sportScope' => 'general'];
            $stages = app(RegulatedEventRules::class)->stages($discipline, $regulation, $classification);
            $event = GameEvent::factory()->create([
                'discipline' => $discipline, 'status' => 'frozen', 'seed' => 'v3:'.$discipline.':'.$count.':'.$repeat,
                'registration_opens_at' => $at->subDay(), 'closes_at' => $at->subMinutes(25),
                'starts_at' => $at->subMinutes(10), 'ends_at' => $at,
                'rules' => ['version' => 3, 'fee' => 25, 'prizes' => [100, 60, 40], 'energy_cost' => 10,
                    'stages' => $stages, 'field_size' => 8, 'starting_npc_count' => 0, 'time_limit' => 360, 'regulation' => $regulation],
            ]);
            foreach (range(1, $count) as $slot) {
                $owner = User::factory()->create(['coins' => 475]);
                $stats = array_fill_keys(['speed', 'strength', 'agility', 'endurance', 'obedience', 'intelligence'], 100);
                $pet = Pet::factory()->for($owner)->for($breed)->create([
                    ...$stats, 'energy' => 100, 'health' => 100, 'satiety' => 100, 'hydration' => 100,
                    'cleanliness' => 100, 'mood' => 100, 'bond' => 100,
                ]);
                $plan = [...$classification, 'stages' => array_fill(0, count($stages), 'careful')];
                $token = (new GameEventRandomness)->token('v3:'.$discipline.':'.$count.':'.$repeat.':'.$slot);
                $snapshot = app(GameEventAdmission::class)->snapshot($event, $pet, $plan, []);
                GameEventEntry::factory()->for($event, 'event')->for($owner)->for($pet)->create([
                    'status' => 'frozen', 'operation_token' => $token, 'plan' => $plan, 'snapshot' => $snapshot,
                    'division' => app(GameEventAdmission::class)->division($event, $pet, $plan),
                ]);
                $pet->forceFill(['energy' => 90, 'activity' => 'competition', 'activity_token' => $token,
                    'activity_started_at' => $event->closes_at, 'activity_ends_at' => $at])->save();
            }
            $queries = 0;
            $sqlMs = 0.0;
            $transactionMs = [];
            if ($calculation !== null) {
                $calculation->elapsedMs = 0.0;
                $calculation->transactionLevels = [];
            }
            memory_reset_peak_usage();
            $measuring = true;
            $started = hrtime(true);
            $processed = app(GameEventProcessor::class)->processDue($at, limit: 1);
            $elapsed = (hrtime(true) - $started) / 1_000_000;
            $peakMiB = memory_get_peak_usage(true) / 1048576;
            $measuring = false;
            $calculationMs = $calculation?->elapsedMs;
            $calculationTransactionLevels = $calculation?->transactionLevels;
            if ($calculationTransactionLevels !== null && count($calculationTransactionLevels) !== 1) {
                throw new RuntimeException('Expected one calculator call during measured settlement.');
            }
            $entries = $event->entries()->with('user', 'pet')->orderBy('id')->get();
            if ($processed !== 1 || $event->fresh()->status !== 'settled' || $entries->count() !== $count
                || $entries->where('status', 'completed')->count() !== $count || count($transactionMs) !== 1) {
                throw new RuntimeException('Incomplete event settlement.');
            }
            $protocol = [];
            foreach ($entries as $entry) {
                $prize = $entry->rank === null ? 0 : ($event->rules['prizes'][$entry->rank - 1] ?? 0);
                if ($entry->prize !== $prize || $entry->user->coins !== 475 + $prize
                    || $entry->experience_awarded === null || $entry->pet->isBusy()) {
                    throw new RuntimeException('Rewards or activity release changed.');
                }
                $protocol[] = [$entry->result, $entry->rank, $entry->prize, $entry->user->experience,
                    PetTitle::query()->where('game_event_entry_id', $entry->id)->orderBy('id')->get(['code', 'kind', 'details'])->toArray()];
            }
            $rewards = CurrencyTransaction::query()->count();
            $effectDigest = hash('sha256', json_encode(regulatedEventBenchmarkState($event), JSON_THROW_ON_ERROR));
            $replayed = app(GameEventProcessor::class)->processDue($at, limit: 1);
            if ($calculation?->transactionLevels !== $calculationTransactionLevels) {
                throw new RuntimeException('Settlement replay invoked the calculator.');
            }
            if ($replayed !== 0 || CurrencyTransaction::query()->count() !== $rewards) {
                throw new RuntimeException('Settlement replay changed effects.');
            }
            if (hash('sha256', json_encode(regulatedEventBenchmarkState($event), JSON_THROW_ON_ERROR)) !== $effectDigest) {
                throw new RuntimeException('Settlement replay changed public state.');
            }
            $sample = ['discipline' => $discipline, 'entries' => $count, 'repeat' => $repeat, 'elapsedMs' => round($elapsed, 3),
                'transactionMs' => round($transactionMs[0], 3), 'queries' => $queries, 'sqlMs' => round($sqlMs, 3),
                'calculationMs' => $calculationMs === null ? null : round($calculationMs, 3),
                'calculationTransactionLevels' => $calculationTransactionLevels,
                'peakMiB' => $peakMiB, 'digest' => hash('sha256', json_encode($protocol, JSON_THROW_ON_ERROR)), 'effectDigest' => $effectDigest];
            $samples[] = $sample;
            echo json_encode($sample, JSON_THROW_ON_ERROR).PHP_EOL;
        }
    }
}
echo json_encode(['verified' => true, 'schema' => $schema, 'php' => PHP_VERSION, 'samples' => $samples], JSON_THROW_ON_ERROR).PHP_EOL;
