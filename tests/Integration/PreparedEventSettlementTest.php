<?php

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\Services\GameEventAdmission;
use App\Modules\Pets\Services\GameEventProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\ObservedEventResults;
use Tests\TestCase;

require_once dirname(__DIR__).'/Fixtures/database-worker-helpers.php';
require_once dirname(__DIR__).'/Fixtures/sport-certificate.php';

uses(TestCase::class, DatabaseTruncation::class);

beforeEach(function () {
    if (DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Prepared settlement races require PostgreSQL.');
    }
    $this->freezeSecond();
    Storage::fake('local');
});

function frozenEventForSettlement(): GameEventEntry
{
    $owner = User::factory()->create(['coins' => 475]);
    $pet = Pet::factory()->for($owner)->create(['energy' => 90]);
    $event = GameEvent::factory()->create(['status' => 'frozen', 'discipline' => 'agility', 'seed' => 'prepared-event',
        'closes_at' => now()->subMinutes(20), 'starts_at' => now()->subMinutes(15), 'ends_at' => now()->subSecond(),
        'rules' => ['version' => 3, 'fee' => 25, 'prizes' => [100, 60, 40], 'energy_cost' => 10, 'field_size' => 1,
            'stages' => ['opening', 'technical', 'finish'], 'regulation' => ['version' => 1, 'system' => 'rkf', 'rank' => 'qualifying', 'format' => 'agility']]]);
    $plan = ['sport_class' => 'agility_1', 'stages' => ['careful', 'careful', 'careful']];
    $snapshot = app(GameEventAdmission::class)->snapshot($event, $pet, $plan, []);
    $snapshot['stats'] = array_fill_keys(array_keys($snapshot['stats']), 100);
    $snapshot['states'] = array_fill_keys(array_keys($snapshot['states']), 100);
    $entry = GameEventEntry::factory()->for($event, 'event')->for($owner)->for($pet)->create([
        'status' => 'frozen', 'plan' => $plan, 'snapshot' => $snapshot, 'division' => 'agility_1',
        'operation_token' => 'f1000000-0000-4000-9000-000000000025',
    ]);
    $pet->forceFill(['activity' => 'competition', 'activity_token' => $entry->operation_token,
        'activity_started_at' => $event->closes_at, 'activity_ends_at' => $event->ends_at])->save();

    return $entry;
}

function preparedEventWorker(GameEventEntry $entry, int $pauses = 1, bool $ownerScope = false): array
{
    $name = 'dog-test-'.Str::uuid();
    $worker = startDatabaseWorker(['action' => 'event-settle', 'name' => $name, 'pauses' => $pauses, 'owner_scope' => $ownerScope,
        'user_id' => $entry->user_id, 'at' => CarbonImmutable::now()->toISOString()]);

    return [$worker, $name];
}

function waitForCalculation(Process $worker, string $name, int $call = 1): int
{
    $disk = Storage::disk('local');
    $path = $name.'/'.$call.'.ready';
    $deadline = microtime(true) + 8;
    do {
        if ($disk->exists($path) && $disk->get($path) !== '') {
            return (int) $disk->get($path);
        }
        if (! $worker->isRunning()) {
            throw new RuntimeException('Event worker exited: '.$worker->getErrorOutput().$worker->getOutput());
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    DB::select('SELECT pg_stat_clear_snapshot()');
    $activity = DB::table('pg_stat_activity')->where('application_name', $name)->first(['state', 'wait_event_type', 'query']);
    throw new RuntimeException('Worker did not complete the expected calculation. PostgreSQL: '.json_encode($activity, JSON_THROW_ON_ERROR));
}

function releaseCalculation(string $name, int $call = 1): void
{
    Storage::disk('local')->put($name.'/'.$call.'.release', 'continue');
}

function completedEventWorker(Process $worker): int
{
    $worker->wait();
    expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput().$worker->getOutput());
    $count = trim($worker->getOutput());
    expect($count)->toBeIn(['0', '1']);

    return (int) $count;
}

test('a frozen event finishes its calculation before waiting for the participant owner lock', function (bool $editDuringWait) {
    $entry = frozenEventForSettlement();
    DB::beginTransaction();
    $worker = null;
    try {
        User::query()->lockForUpdate()->findOrFail($entry->user_id);
        [$worker, $name] = preparedEventWorker($entry);
        expect(waitForCalculation($worker, $name))->toBe(0);
        releaseCalculation($name);
        waitForDatabaseLocks([$name]);
        $blocked = DB::selectOne('SELECT pg_backend_pid() = ANY(pg_blocking_pids(pid)) AS held_here, query FROM pg_stat_activity WHERE application_name = ?', [$name]);
        expect($blocked->held_here)->toBeTrue()->and($blocked->query)->toContain('from "users"', 'for update');
        expect($entry->fresh()->result)->toBeNull();
        if ($editDuringWait) {
            $entry->update(['snapshot' => [...$entry->snapshot, 'career_experience' => 80]]);
        }
        DB::commit();

        expect(completedEventWorker($worker))->toBe(1);
        expect($entry->fresh()->status)->toBe('completed');
        expect($entry->user->fresh()->coins)->toBe(575);
        if ($editDuringWait) {
            expect($entry->fresh()->result['preparation']['careerExperience'])->toBe(80);
            expect(waitForCalculation($worker, $name, 2))->toBe(0);
        }
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $worker?->stop();
    }
})->with(['unchanged entry' => [false], 'entry updated during owner wait' => [true]]);

test('changed frozen inputs are recomputed after releasing the event lock', function (string $change) {
    $entry = frozenEventForSettlement();
    [$worker, $name] = preparedEventWorker($entry);
    try {
        expect(waitForCalculation($worker, $name))->toBe(0);
        $event = $entry->event;
        match ($change) {
            'seed' => $event->update(['seed' => 'replacement-seed']),
            'rules' => $event->update(['rules' => [...$event->rules, 'time_limit' => 1]]),
            'plan' => $entry->update(['plan' => [...$entry->plan, 'stages' => ['bold', 'bold', 'bold']]]),
            'snapshot' => $entry->update(['snapshot' => [...$entry->snapshot, 'stats' => array_fill_keys(array_keys($entry->snapshot['stats']), 5)]]),
            'roster' => GameEventEntry::factory()->for($event, 'event')->create(['status' => 'frozen', 'plan' => $entry->plan,
                'snapshot' => $entry->snapshot, 'division' => $entry->division]),
        };
        $current = $event->entries()->orderBy('id')->get();
        $expected = app(RegulatedEventResults::class)->calculate('agility', $event->rules, $event->seed,
            $current->map(fn (GameEventEntry $row): array => $row->only(['id', 'operation_token', 'is_npc', 'division', 'plan', 'snapshot']))->all(),
            false, config('event_regulations.regulations.shows.placements'));
        releaseCalculation($name);
        expect(completedEventWorker($worker))->toBe(1);
        expect(waitForCalculation($worker, $name, 2))->toBe(0);
        foreach ($current as $row) {
            expect($row->fresh()->result)->toEqual($expected->results[$row->id])
                ->and($row->fresh()->rank)->toBe($expected->ranks[$row->id]);
        }
    } finally {
        $worker->stop();
    }
})->with(['seed', 'rules', 'plan', 'snapshot', 'roster']);

test('a second invalidation falls back to the locked calculation', function () {
    $entry = frozenEventForSettlement();
    [$worker, $name] = preparedEventWorker($entry, pauses: 2);
    try {
        foreach ([1, 2] as $attempt) {
            expect(waitForCalculation($worker, $name, $attempt))->toBe(0);
            $entry->event->update(['rules' => [...$entry->event->rules, 'time_limit' => $attempt]]);
            releaseCalculation($name, $attempt);
        }
        expect(completedEventWorker($worker))->toBe(1);
        expect(waitForCalculation($worker, $name, 3))->toBe(1);
        expect($entry->fresh()->result['eliminated'])->toBeTrue();
        expect($entry->fresh()->rank)->toBeNull();
        expect($entry->user->fresh()->coins)->toBe(475);
    } finally {
        $worker->stop();
    }
});

test('a terminal or rescheduled event discards preparation without publishing', function (bool $cancelled) {
    $entry = frozenEventForSettlement();
    [$worker, $name] = preparedEventWorker($entry);
    try {
        expect(waitForCalculation($worker, $name))->toBe(0);
        $entry->event->update($cancelled ? ['status' => 'cancelled'] : ['ends_at' => now()->addHour()]);
        releaseCalculation($name);

        expect(completedEventWorker($worker))->toBe(0);
        expect($entry->fresh()->status)->toBe('frozen');
        expect($entry->fresh()->result)->toBeNull();
        expect($entry->titles()->count())->toBe(0);
        expect($entry->user->fresh()->coins)->toBe(475);
        expect($entry->pet->fresh()->activity_token)->toBe($entry->operation_token);
    } finally {
        $worker->stop();
    }
})->with(['terminal' => [true], 'rescheduled' => [false]]);

test('global and owner workers publish one complete event and retain a newer activity token', function (bool $exchange) {
    $entry = frozenEventForSettlement();
    $directTitles = ['AGILITY_QUALIFICATION', 'AGILITY_START', 'PLACE_1'];
    if ($exchange) {
        $entry->forceFill(['experience_awarded' => 0])->save();
        $entry->event->update(['rules' => [...$entry->event->rules, 'regulation' => [...$entry->event->rules['regulation'], 'version' => 2]]]);
        $entry->pet->forceFill(['event_profile' => [...($entry->pet->event_profile ?? []), 'registered' => true, 'recognized_rkf' => true]])->save();
        foreach ([1, 2, 3] as $number) {
            specialIntegrationReceipt($entry->pet, $number, 'moscow');
        }
    }
    [$global, $globalName] = preparedEventWorker($entry);
    $owner = null;
    try {
        expect(waitForCalculation($global, $globalName))->toBe(0);
        [$owner, $ownerName] = preparedEventWorker($entry, ownerScope: true);
        expect(waitForCalculation($owner, $ownerName))->toBe(0);
        $replacement = (string) Str::uuid();
        $entry->pet->update(['activity_token' => $replacement]);
        releaseCalculation($globalName);
        releaseCalculation($ownerName);

        $counts = [completedEventWorker($global), completedEventWorker($owner)];
        sort($counts);
        expect($counts)->toBe([0, 1]);
        expect(app(GameEventProcessor::class)->processDue())->toBe(0);
        $entry->refresh();
        expect($entry->status)->toBe('completed')->and($entry->rank)->toBe(1);
        expect($entry->user->coins)->toBe(575);
        expect((int) $entry->user->experience)->toBe($entry->experience_awarded);
        if ($exchange) {
            expect($entry->experience_awarded)->toBe(0);
        } else {
            expect($entry->experience_awarded)->toBeGreaterThan(0);
        }
        expect($entry->pet->activity_token)->toBe($replacement)->and($entry->pet->energy)->toBe(90.0);
        expect($entry->pet->sportRecords()->sole()->starts)->toBe(1);
        expect($entry->titles()->pluck('code')->sort()->values()->all())->toBe($exchange ? [...$directTitles, 'SPORT_REGIONAL_CH'] : $directTitles);
        expect($entry->user->notifications()->get()->where('data.kind', 'competition_result'))->toHaveCount(1);
        $this->assertDatabaseCount('pet_title_consumptions', $exchange ? 3 : 0);
        $this->assertDatabaseCount('currency_transactions', 1);
    } finally {
        $global->stop();
        $owner?->stop();
    }
})->with(['new XP receipt' => [false], 'existing zero XP receipt and title exchange' => [true]]);

test('a worker killed after preparation leaves a frozen event recoverable by the next worker', function () {
    $entry = frozenEventForSettlement();
    [$worker, $name] = preparedEventWorker($entry);
    try {
        expect(waitForCalculation($worker, $name))->toBe(0);
        $worker->stop(0);
        expect($entry->fresh()->status)->toBe('frozen')->and($entry->fresh()->result)->toBeNull();
        expect($entry->event->fresh()->settled_at)->toBeNull();
        expect($entry->user->fresh()->coins)->toBe(475);
        $this->assertDatabaseCount('pet_titles', 0);
        $this->assertDatabaseCount('pet_sport_records', 0);
        $this->assertDatabaseCount('notifications', 0);

        expect(app(GameEventProcessor::class)->processDue())->toBe(1);
        expect($entry->fresh()->status)->toBe('completed');
        expect($entry->user->fresh()->coins)->toBe(575);
    } finally {
        $worker->stop();
    }
});

test('an error during publication rolls back titles, payouts, progress and release together', function (string $point) {
    $entry = frozenEventForSettlement();
    $table = $point === 'titles' ? 'pet_titles' : 'pet_sport_records';
    $interrupted = false;
    DB::listen(function (QueryExecuted $query) use ($entry, $point, $table, &$interrupted): void {
        if ($interrupted || ! str_starts_with($query->sql, 'insert into "'.$table.'"')) {
            return;
        }

        $interrupted = true;
        expect($entry->titles()->count())->toBeGreaterThan(0);
        expect($entry->user->fresh()->coins)->toBe($point === 'titles' ? 475 : 575);
        expect($entry->fresh()->experience_awarded)->toBeNull();
        throw new RuntimeException('Interrupted publication');
    });

    expect(fn () => app(GameEventProcessor::class)->processDue())->toThrow(RuntimeException::class, 'Interrupted publication');

    $entry->refresh();
    expect($entry->status)->toBe('frozen')->and($entry->result)->toBeNull()->and($entry->experience_awarded)->toBeNull();
    expect($entry->event->status)->toBe('frozen')->and($entry->pet->activity_token)->toBe($entry->operation_token);
    expect($entry->user->coins)->toBe(475);
    foreach (['pet_titles', 'pet_title_consumptions', 'currency_transactions', 'pet_sport_records', 'notifications'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect(app(GameEventProcessor::class)->processDue())->toBe(1);
    expect($entry->user->fresh()->coins)->toBe(575)->and($entry->pet->fresh()->activity_token)->toBeNull();
})->with(['titles', 'prize']);

test('a serialization failure retries publication with a fresh event lock and current fingerprint', function (bool $changeInputs) {
    $entry = frozenEventForSettlement();
    $depths = [];
    app()->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
        function (int $depth) use (&$depths): void {
            $depths[] = $depth;
        }));
    DB::unprepared(<<<'SQL'
        CREATE SEQUENCE event_publication_attempt;
        CREATE FUNCTION retry_event_publication() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.status = 'completed' AND nextval('event_publication_attempt') = 1 THEN
                RAISE EXCEPTION 'serialization failure during event publication' USING ERRCODE = '40001';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER retry_event_publication BEFORE UPDATE ON game_event_entries
            FOR EACH ROW EXECUTE FUNCTION retry_event_publication();
        SQL);
    $eventLocks = 0;
    DB::listen(function ($query) use (&$eventLocks): void {
        if (str_contains($query->sql, 'from "game_events"') && str_contains($query->sql, 'for update')) {
            $eventLocks++;
        }
    });
    if ($changeInputs) {
        config(['database.connections.retry_editor' => config('database.connections.pgsql')]);
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $rollback) use ($entry): void {
            if ($rollback->connection->transactionLevel() === 0) {
                DB::connection('retry_editor')->table('game_events')->where('id', $entry->game_event_id)
                    ->update(['rules' => json_encode([...$entry->event->rules, 'time_limit' => 1], JSON_THROW_ON_ERROR)]);
            }
        });
    }
    try {
        expect(app(GameEventProcessor::class)->processDue())->toBe(1);
        expect($eventLocks)->toBe($changeInputs ? 3 : 2)->and($depths)->toBe($changeInputs ? [0, 0] : [0]);
        expect($entry->fresh()->status)->toBe('completed')->and($entry->pet->fresh()->activity_token)->toBeNull();
        expect($entry->fresh()->result['eliminated'])->toBe($changeInputs);
        expect($entry->titles()->count())->toBe($changeInputs ? 1 : 3);
        expect($entry->user->fresh()->coins)->toBe($changeInputs ? 475 : 575);
        expect($entry->pet->sportRecords()->sole()->starts)->toBe(1);
        expect($entry->user->notifications()->get()->where('data.kind', 'competition_result'))->toHaveCount(1);
        $this->assertDatabaseCount('currency_transactions', $changeInputs ? 0 : 1);
    } finally {
        Event::forget(TransactionRolledBack::class);
        DB::purge('retry_editor');
        DB::unprepared('DROP TRIGGER retry_event_publication ON game_event_entries; DROP FUNCTION retry_event_publication(); DROP SEQUENCE event_publication_attempt');
    }
})->with(['unchanged inputs' => [false], 'an edit between attempts' => [true]]);

test('a prepared event covers the current boarding kennel before its prize becomes spendable', function () {
    $entry = frozenEventForSettlement();
    $startedAt = now()->subMinutes(150);
    $owner = $entry->user;
    $other = Pet::factory()->for($owner)->create(['born_at' => $startedAt, 'state_updated_at' => $startedAt, 'stats_updated_at' => $startedAt]);
    [$worker, $name] = preparedEventWorker($entry);
    try {
        expect(waitForCalculation($worker, $name))->toBe(0);
        $owner->forceFill(['coins' => 1, 'boarding_plan' => 'cheap', 'boarding_enabled_at' => $startedAt, 'last_seen_at' => $startedAt])->save();
        $entry->pet->update(['state_updated_at' => now(), 'stats_updated_at' => now()]);
        releaseCalculation($name);

        expect(completedEventWorker($worker))->toBe(1);
        expect($other->fresh()->boarding_periods)->toHaveCount(1);
        $period = $other->fresh()->boarding_periods[0];
        expect($period['ends_at'] - $period['starts_at'])->toBe(3600);
        expect($owner->fresh()->coins)->toBe(100);
        expect(DB::table('currency_transactions')->orderBy('id')->pluck('reason')->all())->toBe(['pet_boarding', 'event_prize']);
    } finally {
        $worker->stop();
    }
});

test('current foreign group members are released after the applicant is deleted during preparation', function () {
    $entry = frozenEventForSettlement();
    $other = Pet::factory()->create();
    $newOwner = $other->user;
    $anchor = $entry->pet;
    $groupInputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';
    [, $rules, , $rows] = $groupInputs('couple_ring');
    $snapshot = $rows[0]['snapshot'];
    $snapshot['members'][0]['id'] = $anchor->id;
    $snapshot['members'][1]['id'] = $other->id;
    $entry->event->update(['discipline' => 'couple', 'rules' => [...$entry->event->rules, ...$rules]]);
    $entry->update(['snapshot' => $snapshot, 'plan' => ['member_ids' => [$other->id], 'stages' => ['balanced', 'balanced', 'balanced']]]);
    $other->forceFill(['activity' => 'competition', 'activity_token' => $entry->operation_token,
        'activity_started_at' => $entry->event->closes_at, 'activity_ends_at' => $entry->event->ends_at])->save();
    [$worker, $name] = preparedEventWorker($entry);
    try {
        expect(waitForCalculation($worker, $name))->toBe(0);
        $anchor->update(['user_id' => $newOwner->id]);
        $entry->user->delete();
        releaseCalculation($name);

        expect(completedEventWorker($worker))->toBe(1);
        expect(waitForCalculation($worker, $name, 2))->toBe(0);
        expect($entry->fresh()->user_id)->toBeNull()->and($entry->fresh()->prize)->toBe(0);
        expect($other->fresh()->activity_token)->toBeNull();
        expect($other->sportRecords()->sole()->starts)->toBe(1);
        $this->assertDatabaseCount('currency_transactions', 0);
    } finally {
        $worker->stop();
    }
});

test('an existing caller transaction calculates inside the locked phase', function () {
    $entry = frozenEventForSettlement();
    $depths = [];
    app()->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
        function (int $depth) use (&$depths): void {
            $depths[] = $depth;
        }));

    DB::beginTransaction();
    try {
        expect(app(GameEventProcessor::class)->processDue())->toBe(1);
        expect($depths)->toBe([2]);
    } finally {
        DB::rollBack();
    }
    expect($entry->fresh()->status)->toBe('frozen');
});

test('a linked final includes its newly frozen virtual team for timely and overdue processing', function (bool $overdue) {
    $inputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';
    [, $rules, , $rows] = $inputs('couple_ring');
    $source = GameEvent::factory()->create(['discipline' => 'conformation', 'status' => 'settled',
        'closes_at' => now()->subMinutes(40), 'starts_at' => now()->subMinutes(30), 'ends_at' => now()->subMinutes(20),
        'rules' => ['version' => 3, 'regulation' => ['system' => 'rkf', 'format' => 'conformation']]]);
    foreach (['male', 'female'] as $slot => $sex) {
        $member = $rows[0]['snapshot']['members'][$slot];
        GameEventEntry::factory()->for($source, 'event')->create(['status' => 'completed', 'is_npc' => true,
            'user_id' => null, 'pet_id' => null, 'fee' => 0, 'plan' => ['exhibition_class' => 'open'], 'result' => ['grade' => 'excellent'],
            'snapshot' => [...$member, 'sex' => $sex, 'age_months' => 36, 'show_family' => ['family' => 'one',
                'dog_id' => -1 - $slot, 'owner_id' => -8]]]);
    }
    $ring = GameEvent::factory()->create(['discipline' => 'couple', 'status' => 'registration', 'closes_at' => $source->closes_at,
        'starts_at' => now()->subMinutes(10), 'ends_at' => now()->subMinute(),
        'rules' => [...$rules, 'field_size' => 8, 'linked_show_id' => $source->id, 'prizes' => [100]]]);
    $depths = [];
    app()->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
        function (int $depth) use (&$depths): void {
            $depths[] = $depth;
        }));
    $processor = app(GameEventProcessor::class);
    if (! $overdue) {
        expect($processor->processDue($ring->starts_at))->toBe(1);
        expect($ring->fresh()->status)->toBe('frozen')->and($depths)->toBe([]);
    }

    expect($processor->processDue())->toBe(1);
    $team = $ring->entries()->sole();
    expect($ring->fresh()->status)->toBe('settled')->and($team->status)->toBe('completed')->and($team->rank)->toBe(1);
    expect(array_column($team->result['members'], 'id'))->toBe([-1, -2]);
    expect(array_column($team->result['ring_awards'], 'code'))->toBe(['COUPLE_BREED_WINNER', 'COUPLE_PLACE_1', 'BEST_COUPLE']);
    expect($depths)->toBe([$overdue ? 1 : 0]);
    expect($processor->processDue())->toBe(0);
})->with(['freeze and settle separately' => [false], 'overdue registration' => [true]]);

test('historical version two events keep their existing simulation', function () {
    $entry = frozenEventForSettlement();
    $entry->event->update(['rules' => [...$entry->event->rules, 'version' => 2]]);
    $depths = [];
    app()->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
        function (int $depth) use (&$depths): void {
            $depths[] = $depth;
        }));

    expect(app(GameEventProcessor::class)->processDue())->toBe(1);

    expect($depths)->toBe([])->and($entry->fresh()->result['version'])->toBe(2);
    expect($entry->fresh()->rank)->toBe(1)->and($entry->user->fresh()->coins)->toBe(575);
});

test('a changed show placement setting invalidates an otherwise identical protocol', function () {
    $entry = frozenEventForSettlement();
    $inputs = require dirname(__DIR__).'/Fixtures/regulated-calculation-inputs.php';
    [, $rules, , $rows] = $inputs('show_v1');
    $entry->event->update(['discipline' => 'conformation', 'rules' => [...$entry->event->rules, ...$rules]]);
    $entry->update(['plan' => $rows[0]['plan'], 'snapshot' => $rows[0]['snapshot']]);
    GameEventEntry::factory()->for($entry->event, 'event')->create(['is_npc' => true, 'fee' => 0, 'user_id' => null, 'pet_id' => null,
        'status' => 'frozen', 'plan' => $entry->plan, 'snapshot' => $entry->snapshot, 'division' => $entry->division]);
    $setting = 'event_regulations.regulations.shows.placements';
    $initial = config($setting);
    $depths = [];
    app()->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
        function (int $depth) use (&$depths, $setting): void {
            $depths[] = $depth;
            config([$setting => 1]);
        }));
    try {
        expect(app(GameEventProcessor::class)->processDue())->toBe(1);
        expect($depths)->toBe([0, 0]);
        expect($entry->event->entries()->whereNotNull('rank')->count())->toBe(1);
    } finally {
        config([$setting => $initial]);
    }
});
