<?php

namespace App\Modules\Pets\Queries;

use App\Models\User;
use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\ItemArtwork;

/**
 * @phpstan-import-type Ammunition from CompetitionAmmunitionRules
 *
 * @phpstan-type EquipmentOption array{
 *     id: int, name: string, imageUrl: string|null, remainingUses: int,
 *     slot: Ammunition['slot'], disciplines: Ammunition['disciplines'], phase: Ammunition['phase'],
 *     sizes: Ammunition['sizes'], modifiers: Ammunition['modifiers'], description: Ammunition['description']
 * }
 */
final class GetEventEquipment
{
    public function __construct(private CompetitionAmmunitionRules $ammunition) {}

    /** @return list<EquipmentOption> */
    public function handle(User $user, string $locale): array
    {
        $items = $user->inventoryItems()
            ->select(['id', 'item_id', 'name', 'remaining_uses', 'characteristics'])
            ->with('item:id,code')
            ->where('remaining_uses', '>', 0)
            ->whereNotNull('characteristics->competition')
            ->orderBy('id')->get();

        $equipment = [];
        foreach ($items as $item) {
            $metadata = $this->ammunition->metadata($item->characteristics);
            if ($metadata === null) {
                continue;
            }

            $equipment[] = [
                'id' => $item->id,
                'name' => $item->name[$locale] ?? $item->name['en'] ?? '',
                'imageUrl' => ItemArtwork::url($item->item->code),
                'remainingUses' => $item->remaining_uses,
                ...$metadata,
            ];
        }

        return $equipment;
    }
}
