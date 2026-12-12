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

final class GameEventSlots
{
    public function __construct(private RegulatedEventRules $rules, private GameEventCalendar $calendar, private GameEventScheduleWriter $writer) {}

    /** @return Generator<int, Closure> */
    public function dailyPriority(CarbonImmutable $at, ScheduledEventRules $schedule): Generator
    {
        $daysAhead = min(1, config('game-events.regulation_calendar.days_ahead'));
        foreach (config('game-events.disciplines') as $discipline => $settings) {
            if ($discipline !== 'progeny') {
                yield from $this->dailySlots($at, $schedule, $discipline, $settings, $daysAhead);
            }
        }
    }

    /**
     * @param  list<Dog>  $breeds
     * @return Generator<int, Closure>
     */
    public function calendarSlots(CarbonImmutable $at, ScheduledEventRules $schedule, array $breeds): Generator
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
            ...$this->rules->simulationSettings($discipline),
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
