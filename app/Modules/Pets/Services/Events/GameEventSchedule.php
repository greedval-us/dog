<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\Dog;
use App\Models\GameEvent;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Calculators\ScheduledEventRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class GameEventSchedule
{
    private const RECOVERY_BATCH = 16;

    private const AFTER_DEADLINE_BATCH = 4;

    private const COMPLETED_KEY = 'game-events:upcoming-calendar';

    private const PROGRESS_KEY = 'game-events:calendar-progress';

    public function __construct(private GameEventSlots $slots, private GameEventScheduleWriter $writer) {}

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
            config('sport_titles.minimum_participants'), config('sport_titles.nosework_strict_first_place'), config('special_exhibitions.sources'),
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
        $schedule = new ScheduledEventRules(
            config('game-events.regulation_calendar'),
            config('event_regulations'),
            array_map(static fn (Dog $breed): int => $breed->id, $breeds),
            config('sport_titles.nosework_strict_first_place', true),
        );
        // Slot indices are relative to today. Keep the cursor at midnight, but certify only a full pass for today's horizon.
        $progress = $batchSize === null ? null : Cache::get(self::PROGRESS_KEY);
        if (($progress['inputs'] ?? null) !== $inputs) {
            $progress = null;
        }
        $today = $at->toDateString();
        $pass = ['inputs' => $inputs, 'date' => $progress['date'] ?? $today, 'dailyDate' => $progress['dailyDate'] ?? $today];

        if ($batchSize === self::RECOVERY_BATCH && $pass['dailyDate'] !== $today) {
            foreach ($this->slots->dailyPriority($at, $schedule) as $create) {
                $create();
                $batchSize--;
            }
            $pass['dailyDate'] = $today;
        }

        $afterId = $progress['afterId'] ?? null;
        if ($afterId === null) {
            $offset = $progress['offset'] ?? 0;
            foreach ($this->slots->calendarSlots($at, $schedule, $breeds) as $index => $create) {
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

    public function ensureRoster(GameEvent $event, ?CarbonImmutable $at = null): void
    {
        $this->writer->refreshRegistration($event, $at ?? CarbonImmutable::now(), withRings: false);
    }
}
