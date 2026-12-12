<?php

namespace App\Modules\Pets\DTO;

use App\Models\GameEvent;
use App\Models\User;
use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\CanicrossKit;
use App\Modules\Pets\Calculators\GameEventPerformance;
use App\Modules\Pets\Calculators\ShowGroupRules;

final readonly class GameEventSummaryData
{
    /** @return array<string, mixed> */
    public static function fromEvent(GameEvent $event, User $user): array
    {
        $show = EventRegulationData::isRegulated($event) && ($event->discipline === 'conformation' || EventRegulationData::isGroupRing($event));
        $simulation = $event->rules['simulation'] ?? ($event->status === 'settled' ? null : config('event_regulations.simulation'));

        return [
            'id' => $event->id,
            'discipline' => $event->discipline,
            'frequency' => $event->frequency,
            'status' => $event->calendarStatus(),
            'startsAt' => $event->starts_at->toIso8601String(),
            'closesAt' => $event->closes_at->toIso8601String(),
            'opensAt' => $event->registration_opens_at->toIso8601String(),
            'fee' => $event->rules['fee'],
            'prizes' => $event->rules['prizes'],
            'entryCount' => (int) $event->getAttribute('entries_count'),
            'hasOwnEntry' => $event->entries->whereIn('status', ['registered', 'frozen', 'completed'])->isNotEmpty(),
            'fieldSize' => (int) ($event->rules['field_size'] ?? 8),
            'calculationVersion' => (int) $event->rules['version'],
            ...($show && $simulation !== null ? [
                'exteriorWeight' => $simulation['exterior_weight'],
                'presentationWeight' => $simulation['presentation_weight'],
            ] : []),
            'offspringLimits' => [
                'min' => (int) config('event_regulations.regulations.shows.progeny_minimum'),
                'max' => (int) config('event_regulations.regulations.shows.progeny_maximum'),
            ],
            'regulation' => EventRegulationData::fromEvent($event, app()->getLocale()),
            'participationRules' => [
                'playerDailyLimit' => (int) config('game-events.daily_limit', 3),
                'petDailyLimit' => (int) config('game-events.pet_daily_limit', 2),
                'petRestHours' => (int) config('game-events.pet_rest_hours', 2),
            ],
            'canRegister' => self::canRegister($event, $user),
            'stages' => array_map(fn (string $key): array => ['key' => $key, 'label' => EventRegulationData::isRegulated($event) ? __('events.stages.'.$key) : $key, 'options' => ['careful', 'balanced', 'bold']], $event->rules['stages']),
        ];
    }

    /** @return array{memberLimits:array{min:int,max:int}|null,requiredGearSlots:list<string>,modifierCap:float,maxConsistencyBonus:float} */
    public static function registrationRules(GameEvent $event): array
    {
        return [
            'memberLimits' => ShowGroupRules::MEMBER_LIMITS[$event->discipline] ?? null,
            'requiredGearSlots' => CanicrossKit::requiredSlots($event->discipline),
            'modifierCap' => CompetitionAmmunitionRules::MODIFIER_CAP,
            'maxConsistencyBonus' => GameEventPerformance::MAX_CAREER_CONSISTENCY,
        ];
    }

    public static function canRegister(GameEvent $event, User $user): bool
    {
        $at = now();

        return $event->status === 'registration' && $at->greaterThanOrEqualTo($event->registration_opens_at) && $at->lessThan($event->closes_at)
            && (! $event->entries->contains('user_id', $user->id) || ($event->discipline === 'conformation' && EventRegulationData::isRegulated($event))
                || EventRegulationData::isGroupRing($event));
    }
}
