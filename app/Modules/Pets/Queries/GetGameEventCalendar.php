<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\User;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\DTO\GameEventSummaryData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\Cursor;

final class GetGameEventCalendar
{
    public const PAGE_SIZE = 30;

    public function __construct(
        private GetCalendarEvents $calendar,
        private GetCalendarShowFinals $showFinals,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{events:list<array<string,mixed>>, openEventPreviews:list<array<string,mixed>>, filters:array{frequency:mixed,kind:mixed,mine:bool}, nextCursor:string|null, previousCursor:string|null}
     */
    public function handle(User $user, array $filters = [], ?Cursor $cursor = null): array
    {
        $query = $this->calendar->forPlayer($user, $filters);
        $mine = (bool) ($filters['mine'] ?? false);
        $page = (clone $query)->orderBy('starts_at')->orderBy('id')->cursorPaginate(self::PAGE_SIZE, ['*'], 'cursor', $cursor);
        $events = $page->getCollection();
        $previews = new Collection;
        if (! $mine && $page->previousCursor() === null && $page->nextCursor() !== null) {
            $represented = $events->filter(fn (GameEvent $event): bool => GameEventSummaryData::canRegister($event, $user))->pluck('discipline')->all();
            $previews = $this->openEventPreviews($query, $user, $represented);
        }
        $finals = $this->showFinals->forShows($events->concat($previews)->values(), $user);
        $card = fn (GameEvent $event): array => [
            ...GameEventSummaryData::fromEvent($event, $user),
            ...($event->discipline === 'conformation' ? ['finals' => $finals[$event->id] ?? []] : []),
        ];

        return [
            'events' => array_values($events->map($card)->all()),
            'openEventPreviews' => array_values($previews->map($card)->all()),
            'filters' => ['frequency' => $filters['frequency'] ?? null, 'kind' => $filters['kind'] ?? null, 'mine' => $mine],
            'nextCursor' => $page->nextCursor()?->encode(),
            'previousCursor' => $page->previousCursor()?->encode(),
        ];
    }

    /**
     * @param  Builder<GameEvent>  $calendar
     * @param  array<int, string>  $represented
     * @return Collection<int,GameEvent>
     */
    private function openEventPreviews(Builder $calendar, User $user, array $represented): Collection
    {
        $at = now();
        $ranked = (clone $calendar)->select('id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY discipline ORDER BY starts_at, id) AS position')
            ->whereNotIn('discipline', $represented)
            ->where('status', 'registration')->where('registration_opens_at', '<=', $at)->where('closes_at', '>', $at)
            ->where(function (Builder $allowed) use ($user): void {
                $allowed->whereDoesntHave('entries', fn (Builder $entries) => $entries->where('user_id', $user->id))
                    ->orWhere(function (Builder $multiple): void {
                        $multiple->where('rules->version', RegulatedEventSimulator::VERSION)->where(function (Builder $formats): void {
                            $formats->where('discipline', 'conformation');
                            foreach (GameEvent::GROUP_DISCIPLINES as $discipline) {
                                $formats->orWhere(fn (Builder $ring) => $ring->where('discipline', $discipline)
                                    ->where('rules->regulation->format', $discipline.'_ring'));
                            }
                        });
                    });
            });
        $ids = GameEvent::query()->fromSub($ranked->toBase(), 'open_events')->where('position', 1)->select('id');

        return $calendar->whereIn('id', $ids)->orderBy('starts_at')->orderBy('id')->get();
    }
}
