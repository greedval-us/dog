<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\CanicrossKit;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\GameEventProtocol;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Pets\Exceptions\GameEventUnavailable;

/** @phpstan-import-type Gear from GameEventProtocol */
final readonly class GameEventEquipment
{
    public function __construct(private CompetitionAmmunitionRules $ammunition) {}

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<Gear>
     */
    public function prepare(User $user, GameEvent $event, Pet $pet, array $ids, bool $lock = false): array
    {
        if ((GameEventDiscipline::from($event->discipline)->isDocumentary() || EventRegulationData::isGroupRing($event)) && $ids !== []) {
            throw new GameEventUnavailable('events.errors.gear');
        }
        if (! array_is_list($ids) || count($ids) > count(CompetitionAmmunitionRules::SLOTS) || count(array_unique($ids)) !== count($ids)
            || count(array_filter($ids, fn ($id): bool => is_int($id) && $id > 0)) !== count($ids)) {
            throw new GameEventUnavailable('events.errors.gear');
        }
        $requiredSlots = CanicrossKit::requiredSlots($event->discipline);
        if ($ids === [] && $requiredSlots === []) {
            return [];
        }

        $query = InventoryItem::query()->where('user_id', $user->id)->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $instances = $query->get();
        if ($instances->count() !== count($ids)) {
            throw new GameEventUnavailable('events.errors.gear');
        }
        $slots = [];
        $gear = [];
        foreach ($instances as $item) {
            $spec = $this->ammunition->metadata($item->characteristics);
            if ($spec === null || isset($slots[$spec['slot']]) || ! in_array($event->discipline, $spec['disciplines'], true)
                || ! in_array($pet->size->value, $spec['sizes'], true) || $item->remaining_uses < 1
                || (in_array($spec['slot'], $requiredSlots, true) && $spec['phase'] !== 'performance')) {
                throw new GameEventUnavailable('events.errors.gear');
            }
            if (EventRegulationData::isRegulated($event) && $event->discipline === 'agility' && $spec['phase'] === 'performance') {
                throw new GameEventUnavailable('events.errors.agility_gear');
            }
            $slots[$spec['slot']] = true;
            $gear[] = ['id' => $item->id, 'name' => $item->name, 'slot' => $spec['slot'], 'phase' => $spec['phase'], 'modifiers' => $spec['modifiers']];
        }
        if (array_diff($requiredSlots, array_keys($slots)) !== []) {
            throw new GameEventUnavailable('events.errors.kit');
        }

        return $gear;
    }
}
