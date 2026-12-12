<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\Dog;
use App\Models\GameEvent;
use App\Modules\Pets\Calculators\GameEventCalendar;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Calculators\ScheduledEventRules;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;

final class GameEventSchedule
{
    private const RECOVERY_BATCH = 16;

    private const AFTER_DEADLINE_BATCH = 4;

    private const COMPLETED_KEY = 'game-events:upcoming-calendar';

    private const PROGRESS_KEY = 'game-events:calendar-progress';

    public function __construct(private RegulatedEventRules $rules, private GameEventCalendar $calendar, private GameEventScheduleWriter $writer) {}

    public function advanceAfterDeadline(): void
    {
        // Reserve the first request for the overdue event. A sustained backlog must still advance the calendar.
        if (! Cache::add(self::PROGRESS_KEY, [])) {
            $this->refresh(self::AFTER_DEADLINE_BATCH);
        }
    }

    public function refreshUpcomingIfNeeded(bool $incremental = false): bool
    {
        return $this->refresh($incremental ? self::RECOVERY_BATCH : null);
    }

    private function refresh(?int $batchSize): bool
    {
        $at = CarbonImmutable::now(config('game-events.timezone'));
        $breeds = $this->recognizedBreeds();
        $inputs = hash('sha256', serialize([
            array_map(static fn (Dog $breed): array => $breed->getAttributes(), $breeds),
            RegulatedEventSimulator::VERSION, GameEventRoster::SHOW_FAMILY_VERSION,
            config('game-events'), config('event_regulations'), config('event_breeds'),
            config('sport_titles.minimum_participants'), config('special_exhibitions.sources'),
        ]));
        $fingerprint = $at->toDateString().':'.$inputs;
        $completed = Cache::get(self::COMPLETED_KEY);
        if ($completed === $fingerprint && GameEvent::query()->where('status', 'registration')->where('closes_at', '>', $at->utc())->exists()) {
            return true;
        }
        if ($completed !== null) {
            Cache::forget(self::COMPLETED_KEY);
        }

        if (! $this->prepareCalendar($at, $breeds, $inputs, $batchSize)) {
            return false;
        }

        Cache::put(self::COMPLETED_KEY, $fingerprint, $at->addDay());
        Cache::forget(self::PROGRESS_KEY);

        return true;
    }

    public function ensureUpcoming(?CarbonImmutable $at = null): void
    {
        Cache::forget(self::COMPLETED_KEY);
        Cache::forget(self::PROGRESS_KEY);
        $this->prepareCalendar(($at ?? CarbonImmutable::now())->setTimezone(config('game-events.timezone')), $this->recognizedBreeds());
    }

    /** @return list<Dog> */
    private function recognizedBreeds(): array
    {
        return array_values(Dog::query()->where('event_profile->recognized_rkf', true)->orderBy('id')
            ->get(['id', 'breed', 'size', 'event_profile'])->all());
    }

    /** @param list<Dog> $breeds */
    private function prepareCalendar(CarbonImmutable $at, array $breeds, ?string $inputs = null, ?int $batchSize = null): bool
    {
        $schedule = new ScheduledEventRules(config('game-events.regulation_calendar'), config('event_regulations'),
            array_map(static fn (Dog $breed): int => $breed->id, $breeds));
        // Slot indices are relative to today. Keep the cursor at midnight, but certify only a full pass for today's horizon.
        $progress = $batchSize === null ? null : Cache::get(self::PROGRESS_KEY);
        if (($progress['inputs'] ?? null) !== $inputs) {
            $progress = null;
        }
        $today = $at->toDateString();
        $pass = ['inputs' => $inputs, 'date' => $progress['date'] ?? $today, 'dailyDate' => $progress['dailyDate'] ?? $today];

        if ($batchSize === self::RECOVERY_BATCH && $pass['dailyDate'] !== $today) {
            $daysAhead = min(1, config('game-events.regulation_calendar.days_ahead'));
            foreach (config('game-events.disciplines') as $discipline => $settings) {
                if ($discipline === 'progeny') {
                    continue;
                }
                foreach ($this->dailySlots($at, $schedule, $discipline, $settings, $daysAhead) as $create) {
                    $create();
                    $batchSize--;
                }
            }
            $pass['dailyDate'] = $today;
        }

        $afterId = $progress['afterId'] ?? null;
        if ($afterId === null) {
            $offset = $progress['offset'] ?? 0;
            foreach ($this->calendarSlots($at, $schedule, $breeds) as $index => $create) {
                if ($index < $offset) {
                    continue;
                }
                if ($batchSize !== null && $index >= $offset + $batchSize) {
                    Cache::forever(self::PROGRESS_KEY, [...$pass, 'offset' => $index]);

                    return false;
                }
                $create();
            }

            $this->writer->cancelLegacyRings($at);
            $afterId = 0;
            if ($batchSize !== null) {
                Cache::forever(self::PROGRESS_KEY, [...$pass, 'afterId' => 0]);

                return false;
            }
        }

        $events = GameEvent::query()->where('status', 'registration')->where('closes_at', '>', $at->utc())
            ->where('id', '>', $afterId)->lazyById($batchSize ?? 500);
        $processed = 0;
        foreach ($events as $event) {
            $this->writer->refreshRegistration($event, $at, withRings: true);
            $processed++;
            if ($processed === $batchSize) {
                Cache::forever(self::PROGRESS_KEY, [...$pass, 'afterId' => $event->id]);

                return false;
            }
        }

        if ($pass['date'] !== $today) {
            Cache::forget(self::PROGRESS_KEY);

            return false;
        }

        return true;
    }

    /**
     * @param  list<Dog>  $breeds
     * @return Generator<int, Closure>
     */
    private function calendarSlots(CarbonImmutable $at, ScheduledEventRules $schedule, array $breeds): Generator
    {
        $calendar = config('game-events.regulation_calendar');
        $sunday = $at->startOfWeek()->addDays(6)->setTimeFromTimeString($calendar['weekly_time']);
        $monthEnd = $at->endOfMonth()->setTimeFromTimeString($calendar['monthly_time']);
        $nextMonthEnd = $at->startOfMonth()->addMonth()->endOfMonth()->setTimeFromTimeString($calendar['monthly_time']);
        foreach (config('game-events.disciplines') as $discipline => $settings) {
            $discipline = GameEventDiscipline::from($discipline)->value;
            if ($discipline === 'progeny') {
                continue;
            }
            foreach ($this->dailySlots($at, $schedule, $discipline, $settings, $calendar['days_ahead']) as $create) {
                yield $create;
            }
            foreach ([$sunday, $sunday->addWeek()] as $date) {
                yield fn () => $this->create($schedule, $discipline, 'weekly', $date, $at, $settings);
            }
            foreach ([$monthEnd, $nextMonthEnd] as $date) {
                yield fn () => $this->create($schedule, $discipline, 'monthly', $date, $at, $settings);
            }
        }
        foreach ($this->specialExhibitions($at, $schedule, $breeds) as $create) {
            yield $create;
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return Generator<int, Closure>
     */
    private function dailySlots(CarbonImmutable $at, ScheduledEventRules $schedule, string $discipline, array $settings, int $daysAhead): Generator
    {
        foreach (range(0, $daysAhead) as $offset) {
            $start = $at->startOfDay()->addDays($offset)->setTimeFromTimeString($settings['daily_time']);
            yield fn () => $this->create($schedule, $discipline, 'daily', $start, $at, $settings);
            if ($discipline === 'nosework') {
                yield fn () => $this->create($schedule, $discipline, 'daily', $start->subHours(config('game-events.regulation_calendar.odor_test_lead_hours')), $at, $settings, odorTest: true);
            }
            if ($discipline === 'conformation') {
                yield fn () => $this->create($schedule, $discipline, 'daily', $start->addHours(config('game-events.regulation_calendar.specialty_delay_hours')), $at, $settings, specialty: true);
            }
        }
    }

    public function ensureRoster(GameEvent $event, ?CarbonImmutable $at = null): void
    {
        $this->writer->refreshRegistration($event, $at ?? CarbonImmutable::now(), withRings: false);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $overrides
     */
    private function create(ScheduledEventRules $schedule, string $discipline, string $frequency, CarbonImmutable $startsAt, CarbonImmutable $at, array $settings, bool $odorTest = false, bool $specialty = false, array $overrides = []): void
    {
        $closesAt = $startsAt->subMinutes(config('game-events.closing_minutes', 15));
        if ($closesAt->lessThanOrEqualTo($at)) {
            return;
        }
        $opensAt = isset($overrides['specialShow']) ? $startsAt->subDay() : match ($frequency) {
            'weekly' => $startsAt->subWeek(),
            'monthly' => $startsAt->subDays(30),
            default => $startsAt->subDay(),
        };
        $fees = config('game-events.frequencies.'.$frequency);
        $regulation = $schedule->regulation($discipline, $frequency, $startsAt, $odorTest, $specialty, $overrides);
        $sportScope = $regulation['sportScope'] ?? 'general';
        $minimum = config('sport_titles.minimum_participants.'.$sportScope.'.'.$discipline.'.'.($regulation['system'] === 'fci' ? 'international' : $regulation['rank']), 0);
        $rules = [
            'version' => RegulatedEventSimulator::VERSION, 'fee' => $fees['fee'], 'prizes' => $fees['prizes'],
            'stages' => $this->rules->stages($discipline, $regulation, []), 'energy_cost' => $settings['energy_cost'],
            'field_size' => max(config('game-events.field_size', 8), $minimum), 'time_limit' => config('game-events.regulation_calendar.maximum_course_seconds'),
            'regulation' => $regulation,
        ];
        $identity = ['discipline' => $discipline, 'frequency' => $frequency, 'starts_at' => $startsAt->utc()];
        $attributes = [
            'registration_opens_at' => $opensAt->utc(), 'closes_at' => $closesAt->utc(),
            'ends_at' => $startsAt->addMinutes(config('game-events.duration_minutes', 10))->utc(),
            'rules' => $rules,
        ];
        $this->writer->store($identity, $attributes, $at);
    }

    /**
     * @param  list<Dog>  $breeds
     * @return Generator<int, Closure>
     */
    private function specialExhibitions(CarbonImmutable $at, ScheduledEventRules $schedule, array $breeds): Generator
    {
        $calendar = config('game-events.special_calendar');
        $reserved = array_fill_keys([
            config('game-events.regulation_calendar.monthly_time'), ...array_column($calendar['events'], 'time'), ...$calendar['reserved_times'],
        ], true);
        $settings = config('game-events.disciplines.conformation');
        $existing = GameEvent::query()->where('discipline', 'conformation')->where('frequency', 'monthly')
            ->whereBetween('starts_at', [$at->startOfDay()->utc(), $at->addDays($calendar['days_ahead'])->endOfDay()->utc()])
            ->orderBy('starts_at')->get(['starts_at', 'rules->regulation->breedId as breed_id', 'rules->regulation->specialShow as special_show'])
            ->groupBy(fn (GameEvent $event): string => $event->starts_at->setTimezone($at->timezone)->toDateString());
        foreach (range(0, $calendar['days_ahead']) as $offset) {
            $date = $at->startOfDay()->addDays($offset);
            $edition = $this->calendar->editionAt($date);
            foreach ($calendar['events'] as $showIndex => $show) {
                $startsAt = $date->setTimeFromTimeString($show['time']);
                $judges = config('game-events.regulation_calendar.judges');
                $judge = $judges[($edition['monthIndex'] + $showIndex) % count($judges)];
                $source = config('special_exhibitions.sources.'.(in_array($show['specialShow'], ['eurasia', 'russia'], true) ? $show['specialShow'] : 'titles'));
                yield fn () => $this->create($schedule, 'conformation', 'monthly', $startsAt, $at, $settings, overrides: [
                    'system' => 'rkf', 'country' => 'RU', 'region' => 'moscow', 'rank' => 'cac_rkf_special', 'format' => 'conformation',
                    'specialShow' => $show['specialShow'], 'showLeg' => $show['showLeg'],
                    'judgeId' => $judge['id'], 'judgeName' => $judge['name'],
                    'showYear' => $edition['showYear'], 'showEdition' => $edition['showEdition'],
                    'sourceUrl' => $source,
                    'sources' => [['key' => $show['specialShow'], 'url' => $source], ['key' => 'rkf_championships', 'url' => config('special_exhibitions.sources.titles')]],
                ]);
            }
            $reservedTimes = $reserved;
            $assigned = [];
            foreach ($existing->get($date->toDateString(), []) as $show) {
                $start = $show->starts_at->setTimezone($at->timezone);
                $reservedTimes[$start->format('H:i')] = true;
                $breedId = $show->getAttribute('breed_id');
                if ($breedId !== null && in_array($show->getAttribute('special_show'), ['national_club', 'national_breed'], true)) {
                    $assigned[$breedId] ??= $start;
                }
            }
            $breedStartsAt = $date->setTimeFromTimeString($calendar['breed_time']);
            foreach ($breeds as $breed) {
                $profile = $breed->eventProfileDefaults();
                $series = $profile['club_system'] === 'nkp' ? 'national_club' : 'national_breed';
                $startsAt = $assigned[$breed->id] ?? null;
                if ($startsAt === null) {
                    while (isset($reservedTimes[$breedStartsAt->format('H:i')])) {
                        $breedStartsAt = $breedStartsAt->addMinutes($calendar['breed_interval_minutes']);
                    }
                    $startsAt = $breedStartsAt;
                    $breedStartsAt = $breedStartsAt->addMinutes($calendar['breed_interval_minutes']);
                }
                yield fn () => $this->create($schedule, 'conformation', 'monthly', $startsAt, $at, $settings, overrides: [
                    'system' => 'rkf', 'country' => 'RU', 'rank' => 'specialty', 'format' => 'conformation', 'breedId' => $breed->id,
                    'specialShow' => $series, 'showLeg' => '', 'showYear' => $edition['showYear'], 'showEdition' => $edition['showEdition'],
                    'sourceUrl' => config('special_exhibitions.sources.shows'),
                    'sources' => [['key' => 'rkf_shows_2026', 'url' => config('special_exhibitions.sources.shows')], ['key' => 'rkf_championships', 'url' => config('special_exhibitions.sources.titles')]],
                ]);
            }
        }
    }
}
