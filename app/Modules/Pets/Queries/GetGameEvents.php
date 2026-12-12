<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\User;
use App\Modules\Pets\DTO\EventRegulationData;
use Illuminate\Pagination\Cursor;

final class GetGameEvents
{
    public const PAGE_SIZE = GetGameEventCalendar::PAGE_SIZE;

    public function __construct(
        private GetGameEventCalendar $calendar,
        private GetGameEventDetails $details,
        private GetGameEventRegistrationDogs $dogs,
        private GetEventEquipment $equipment,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{events:list<array<string,mixed>>, openEventPreviews:list<array<string,mixed>>, filters:array{frequency:mixed,kind:mixed,mine:bool}, nextCursor:string|null, previousCursor:string|null}
     */
    public function index(User $user, array $filters = [], ?Cursor $cursor = null): array
    {
        return $this->calendar->handle($user, $filters, $cursor);
    }

    /** @return array<string, mixed> */
    public function show(User $user, GameEvent $event, string $locale): array
    {
        return [
            ...$this->showState($user, $event, $locale),
            'dogs' => $this->registrationDogs($user, $locale, $event),
            'equipment' => $this->registrationEquipment($user, $locale, $event),
        ];
    }

    /** @return array{event:array<string, mixed>, entry:array<string, mixed>|null, ownEntries:list<array<string, mixed>>} */
    public function showState(User $user, GameEvent $event, string $locale, ?string $division = null, ?int $selectedPetId = null): array
    {
        return $this->details->handle($user, $event, $locale, $division, $selectedPetId);
    }

    /** @return list<array<string, mixed>> */
    public function registrationDogs(User $user, string $locale, ?GameEvent $event = null): array
    {
        return $this->dogs->handle($user, $locale, $event);
    }

    /** @return list<array<string, mixed>> */
    public function registrationEquipment(User $user, string $locale, ?GameEvent $event = null): array
    {
        if ($event !== null && (EventRegulationData::isGroupRing($event) || EventRegulationData::isDocumentary($event))) {
            return [];
        }

        return $this->equipment->handle($user, $locale);
    }
}
