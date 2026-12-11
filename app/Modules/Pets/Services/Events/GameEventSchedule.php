<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\Dog;
use App\Models\GameEvent;
use App\Modules\Pets\Calculators\GameEventCalendar;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class GameEventSchedule
{
    private const RECOVERY_BATCH = 16;

    private const AFTER_DEADLINE_BATCH = 4;

    private const COMPLETED_KEY = 'game-events:upcoming-calendar';

    private const PROGRESS_KEY = 'game-events:calendar-progress';

    public function __construct(private RegulatedEventRules $rules, private GameEventCalendar $calendar, private GameEventRoster $roster) {}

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
        $breeds = Dog::query()->where('event_profile->recognized_rkf', true)->orderBy('id')
            ->toBase()->get(['id', 'breed', 'size', 'event_profile'])->all();
        $inputs = hash('sha256', serialize([
            $breeds, RegulatedEventSimulator::VERSION, GameEventRoster::SHOW_FAMILY_VERSION,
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

        if (! $this->prepareCalendar($at, $inputs, $batchSize)) {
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
        $this->prepareCalendar(($at ?? CarbonImmutable::now())->setTimezone(config('game-events.timezone')));
    }

    private function prepareCalendar(CarbonImmutable $at, ?string $inputs = null, ?int $batchSize = null): bool
    {
        // Slot indices are relative to today. Keep the cursor at midnight, but certify only a full pass for today's horizon.
        $progress = $batchSize === null ? null : Cache::get(self::PROGRESS_KEY);
        if (($progress['inputs'] ?? null) !== $inputs) {
            $progress = null;
        }
        $today = $at->toDateString();
        $pass = ['inputs' => $inputs, 'date' => $progress['date'] ?? $today, 'dailyDate' => $progress['dailyDate'] ?? $today];

        if ($batchSize === self::RECOVERY_BATCH && $pass['dailyDate'] !== $today) {
            foreach (config('game-events.disciplines') as $discipline => $settings) {
                if ($discipline === 'progeny') {
                    continue;
                }
                foreach ($this->dailySlots($at, $discipline, $settings, 1) as $create) {
                    $create();
                    $batchSize--;
                }
            }
            $pass['dailyDate'] = $today;
        }

        $afterId = $progress['afterId'] ?? null;
        if ($afterId === null) {
            $offset = $progress['offset'] ?? 0;
            foreach ($this->calendarSlots($at) as $index => $create) {
                if ($index < $offset) {
                    continue;
                }
                if ($batchSize !== null && $index >= $offset + $batchSize) {
                    Cache::forever(self::PROGRESS_KEY, [...$pass, 'offset' => $index]);

                    return false;
                }
                $create();
            }

            $this->cancelLegacyRings($at);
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
            if ($event->discipline === 'conformation' && ($event->rules['version'] ?? null) === RegulatedEventSimulator::VERSION) {
                DB::transaction(function () use ($event, $at): void {
                    $show = GameEvent::query()->whereKey($event->id)->where('status', 'registration')
                        ->where('closes_at', '>', $at->utc())->lockForUpdate()->first();
                    if ($show !== null) {
                        $this->groupRings($show, $at);
                    }
                }, attempts: 3);
            }
            $this->ensureRoster($event, $at);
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

    /** @return Generator<int, Closure> */
    private function calendarSlots(CarbonImmutable $at): Generator
    {
        foreach (config('game-events.disciplines') as $discipline => $settings) {
            $discipline = GameEventDiscipline::from($discipline)->value;
            if ($discipline === 'progeny') {
                continue;
            }
            foreach ($this->dailySlots($at, $discipline, $settings, 7) as $create) {
                yield $create;
            }
            $sunday = $at->startOfWeek()->addDays(6)->setTime(20, 0);
            foreach ([$sunday, $sunday->addWeek()] as $date) {
                yield fn () => $this->create($discipline, 'weekly', $date, $at, $settings);
            }
            $monthEnd = $at->endOfMonth()->setTime(20, 30);
            foreach ([$monthEnd, $at->startOfMonth()->addMonth()->endOfMonth()->setTime(20, 30)] as $date) {
                yield fn () => $this->create($discipline, 'monthly', $date, $at, $settings);
            }
        }
        foreach ($this->specialExhibitions($at) as $create) {
            yield $create;
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return Generator<int, Closure>
     */
    private function dailySlots(CarbonImmutable $at, string $discipline, array $settings, int $daysAhead): Generator
    {
        foreach (range(0, $daysAhead) as $offset) {
            $start = $at->startOfDay()->addDays($offset)->setTimeFromTimeString($settings['daily_time']);
            yield fn () => $this->create($discipline, 'daily', $start, $at, $settings);
            if ($discipline === 'nosework') {
                yield fn () => $this->create($discipline, 'daily', $start->subHours(config('game-events.regulation_calendar.odor_test_lead_hours')), $at, $settings, odorTest: true);
            }
            if ($discipline === 'conformation') {
                yield fn () => $this->create($discipline, 'daily', $start->addHours(config('game-events.regulation_calendar.specialty_delay_hours')), $at, $settings, specialty: true);
            }
        }
    }

    public function ensureRoster(GameEvent $event, ?CarbonImmutable $at = null): void
    {
        $at ??= CarbonImmutable::now();
        if ($event->status !== 'registration' || ! $event->closes_at->isAfter($at) || ! $this->roster->needsInitialization($event)) {
            return;
        }

        DB::transaction(function () use ($event, $at): void {
            $locked = GameEvent::query()->whereKey($event->id)->where('status', 'registration')
                ->where('closes_at', '>', $at->utc())->lockForUpdate()->first();
            if ($locked !== null) {
                $this->roster->initialize($locked);
            }
        }, attempts: 3);
    }

    private function cancelLegacyRings(CarbonImmutable $at): void
    {
        GameEvent::query()->where('discipline', 'progeny')->where('status', 'registration')->where('closes_at', '>', $at->utc())
            ->where(fn ($query) => $query->whereNull('rules->regulation->format')->orWhere('rules->regulation->format', '!=', 'progeny_ring'))
            ->whereDoesntHave('entries')->update(['status' => 'cancelled']);
    }

    /** The caller owns the show row. An existing ring keeps its published times across configuration changes. */
    private function groupRings(GameEvent $show, CarbonImmutable $at): void
    {
        $existing = GameEvent::query()->where('closes_at', $show->closes_at)
            ->where('rules->linked_show_id', $show->id)->orderBy('id')->get();
        $freezeAt = $show->ends_at;
        foreach (config('game-events.progeny_ring.disciplines', ['progeny', 'couple', 'breeders']) as $discipline) {
            $ring = $existing->firstWhere('discipline', $discipline);
            $rules = ['version' => RegulatedEventSimulator::VERSION, 'fee' => $show->rules['fee'], 'prizes' => $show->rules['prizes'],
                'energy_cost' => config('game-events.progeny_ring.energy_cost', 5), 'field_size' => $show->rules['field_size'], 'starting_npc_count' => 0, 'linked_show_id' => $show->id,
                'group_freezes_at' => $ring?->rules['group_freezes_at'] ?? $freezeAt->utc()->toIso8601String(), 'stages' => ['type', 'uniformity', 'movement'],
                'regulation' => [...$show->rules['regulation'], 'rank' => $discipline, 'format' => $discipline.'_ring']];
            if ($ring === null) {
                $startsAt = $freezeAt->addMinutes(config('game-events.progeny_ring.delay_minutes', 10));
                do {
                    $ring = GameEvent::query()->firstOrCreate(['discipline' => $discipline, 'frequency' => $show->frequency, 'starts_at' => $startsAt], [
                        'status' => 'registration', 'registration_opens_at' => $show->registration_opens_at, 'closes_at' => $show->closes_at,
                        'ends_at' => $startsAt->addMinutes(config('game-events.duration_minutes', 10)), 'rules' => $rules, 'seed' => bin2hex(random_bytes(16)),
                    ]);
                    $startsAt = $startsAt->addMinute();
                } while (($ring->rules['linked_show_id'] ?? null) !== $show->id);
            }
            $this->upgradeEmptyRegistration($ring, $rules, $at);
            $freezeAt = $ring->ends_at;
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $overrides
     */
    private function create(string $discipline, string $frequency, CarbonImmutable $startsAt, CarbonImmutable $at, array $settings, bool $odorTest = false, bool $specialty = false, array $overrides = []): void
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
        $regulation = [...$this->regulation($discipline, $frequency, $startsAt, $odorTest, $specialty), ...$overrides];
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
            'status' => 'registration', 'registration_opens_at' => $opensAt->utc(), 'closes_at' => $closesAt->utc(),
            'ends_at' => $startsAt->addMinutes(config('game-events.duration_minutes', 10))->utc(),
            'seed' => bin2hex(random_bytes(16)),
            'rules' => $rules,
        ];
        $event = GameEvent::query()->where($identity)->first();
        if ($event === null) {
            DB::transaction(function () use ($identity, $attributes, $at): void {
                $created = GameEvent::query()->firstOrCreate($identity, $attributes);
                if ($created->wasRecentlyCreated) {
                    $this->roster->initialize($created);
                    if ($created->discipline === 'conformation') {
                        $this->groupRings($created, $at);
                    }
                }
            }, attempts: 3);

            return;
        }
        $this->upgradeEmptyRegistration($event, $rules, $at);
    }

    /** @param  array<string, mixed>  $rules */
    private function upgradeEmptyRegistration(GameEvent $event, array $rules, CarbonImmutable $at): void
    {
        if ($this->needsUpgrade($event, $rules)) {
            DB::transaction(function () use ($event, $rules, $at): void {
                $locked = GameEvent::query()->lockForUpdate()->findOrFail($event->id);
                if ($this->needsUpgrade($locked, $rules) && $locked->status === 'registration' && $locked->closes_at->isAfter($at)
                    && ! $locked->entries()->where(fn ($entries) => $entries->where('is_npc', false)->orWhere('status', '!=', 'registered'))->exists()) {
                    if (! isset($rules['linked_show_id']) && ! $this->versionChanged($locked, $rules)) {
                        $locked->update(['rules' => [...$locked->rules, 'fee' => $rules['fee']]]);
                    } else {
                        $locked->entries()->where('is_npc', true)->where('status', 'registered')->delete();
                        $locked->update(['rules' => $rules]);
                        $this->roster->initialize($locked);
                    }
                    if ($locked->discipline === 'conformation') {
                        $this->groupRings($locked, $at);
                    }
                }
            }, attempts: 3);
        }
    }

    /** @param array<string, mixed> $rules */
    private function needsUpgrade(GameEvent $event, array $rules): bool
    {
        if (isset($rules['linked_show_id'])) {
            return ($event->rules['linked_show_id'] ?? null) === $rules['linked_show_id'] && $event->rules != $rules;
        }

        return ($event->rules['fee'] ?? null) !== $rules['fee'] || $this->versionChanged($event, $rules);
    }

    /** @param array<string, mixed> $rules */
    private function versionChanged(GameEvent $event, array $rules): bool
    {
        return ($event->rules['version'] ?? 0) !== $rules['version']
            || ($event->rules['regulation']['version'] ?? 0) !== ($rules['regulation']['version'] ?? 0);
    }

    /** @return array<string,mixed> */
    private function regulation(string $discipline, string $frequency, CarbonImmutable $at, bool $odorTest, bool $specialty): array
    {
        $calendar = config('game-events.regulation_calendar');
        $day = (int) $at->utc()->startOfDay()->diffInDays(CarbonImmutable::create(2026, 1, 1, 0, 0, 0, 'UTC'), absolute: true);
        $choices = $calendar['disciplines'][$discipline][$frequency];
        $choice = $specialty ? ['rank' => 'specialty'] : $choices[$day % count($choices)];
        $international = ($choice['system'] ?? 'rkf') === 'fci';
        $country = $international ? ($choice['country'] ?? $calendar['international_countries'][intdiv($day, count($choices)) % count($calendar['international_countries'])]) : 'RU';
        $judge = $calendar['judges'][($day + intdiv($day, 7)) % count($calendar['judges'])];
        $regulation = [
            'version' => config('event_regulations.version'), 'system' => $international ? 'fci' : 'rkf',
            'rank' => $choice['rank'], 'format' => $odorTest ? 'odor_test' : ($choice['format'] ?? $discipline),
            'country' => $country, 'region' => $international ? strtolower($country) : $calendar['regions'][$day % count($calendar['regions'])],
            'judgeId' => $judge['id'], 'judgeName' => $judge['name'],
            'sourceUrl' => config('event_regulations.sources.'.match ($discipline) {
                'conformation', 'progeny' => $international ? 'fci_shows_2026' : 'rkf_shows_2026',
                'agility' => $international ? 'fci_agility' : 'rkf_agility_2026',
                'nosework' => 'rkf_nosework_2026_09', 'canicross' => 'rkf_racing_2026_06',
                default => throw new \InvalidArgumentException('Unknown scheduled event discipline.'),
            }),
            'sportScope' => $choice['sportScope'] ?? 'general',
        ];
        if ($odorTest) {
            $regulation['rank'] = 'qualifying';
        }
        if ($choice['rank'] === 'specialty') {
            $breeds = Dog::query()->where('event_profile->recognized_rkf', true)->orderBy('id')->pluck('id');
            if ($breeds->isNotEmpty()) {
                $regulation['breedId'] = $breeds[$day % $breeds->count()];
            } else {
                $regulation['rank'] = 'cac_cf';
            }
        }
        if ($regulation['sportScope'] === 'breed') {
            $breeds = Dog::query()->where('event_profile->recognized_rkf', true)->orderBy('id')->pluck('id');
            if ($breeds->isNotEmpty()) {
                $regulation['breedId'] = $breeds[$day % $breeds->count()];
            } else {
                $regulation['sportScope'] = 'general';
            }
        }
        if ($discipline === 'agility' && ! $international && in_array($regulation['rank'], ['certificate', 'championship', 'cup', 'cac_rkf', 'cac_rkf_special'], true)) {
            $regulation['format'] = 'agility_combined';
        }
        if ($discipline === 'nosework' && in_array($regulation['rank'], ['certificate', 'championship', 'cup', 'cac_rkf', 'cac_rkf_special'], true)) {
            $regulation['certificatePolicy'] = 'nw_first_place';
        }
        $regulation['sources'] = [
            ['key' => 'discipline', 'url' => $regulation['sourceUrl']],
            ['key' => GameEventDiscipline::from($discipline)->isExhibition() ? 'rkf_championships' : 'rkf_sport_titles', 'url' => config('event_regulations.sources.'.(GameEventDiscipline::from($discipline)->isExhibition() ? 'rkf_championships' : 'rkf_sport_titles'))],
        ];

        return $regulation;
    }

    /** @return Generator<int, Closure> */
    private function specialExhibitions(CarbonImmutable $at): Generator
    {
        $calendar = config('game-events.special_calendar');
        $settings = config('game-events.disciplines.conformation');
        $breeds = Dog::query()->where('event_profile->recognized_rkf', true)->orderBy('id')->get();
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
                yield fn () => $this->create('conformation', 'monthly', $startsAt, $at, $settings, overrides: [
                    'system' => 'rkf', 'country' => 'RU', 'region' => 'moscow', 'rank' => 'cac_rkf_special', 'format' => 'conformation',
                    'specialShow' => $show['specialShow'], 'showLeg' => $show['showLeg'],
                    'judgeId' => $judge['id'], 'judgeName' => $judge['name'],
                    'showYear' => $edition['showYear'], 'showEdition' => $edition['showEdition'],
                    'sourceUrl' => $source,
                    'sources' => [['key' => $show['specialShow'], 'url' => $source], ['key' => 'rkf_championships', 'url' => config('special_exhibitions.sources.titles')]],
                ]);
            }
            $reservedTimes = array_fill_keys([...array_column($calendar['events'], 'time'), ...$calendar['reserved_times']], true);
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
                yield fn () => $this->create('conformation', 'monthly', $startsAt, $at, $settings, overrides: [
                    'system' => 'rkf', 'country' => 'RU', 'rank' => 'specialty', 'format' => 'conformation', 'breedId' => $breed->id,
                    'specialShow' => $series, 'showLeg' => '', 'showYear' => $edition['showYear'], 'showEdition' => $edition['showEdition'],
                    'sourceUrl' => config('special_exhibitions.sources.shows'),
                    'sources' => [['key' => 'rkf_shows_2026', 'url' => config('special_exhibitions.sources.shows')], ['key' => 'rkf_championships', 'url' => config('special_exhibitions.sources.titles')]],
                ]);
            }
        }
    }
}
