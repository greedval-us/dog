<?php

namespace App\Modules\Inventory;

use App\Modules\Pets\DTO\GameEventProtocol;

/** @phpstan-import-type Gear from GameEventProtocol */
final class CanicrossKit
{
    public const array REQUIRED_SLOTS = ['body', 'line', 'handler'];

    public const CATALOGUE = [
        ['canicross_y_harness', 'Беговая Y-шлейка', 'Running Y-harness', 'body', ['canicross'], 'performance', ['medium', 'large'], ['stamina' => 0.05, 'pace' => -0.03], 120, false, 'Распределяет тягу для ровного экономного бега.', 'Distributes pull for steady economical running.'],
        ['canicross_elastic_line', 'Беговая эластичная потяжка', 'Elastic running line', 'line', ['canicross'], 'performance', ['small', 'medium', 'large'], ['precision' => 0.04, 'pace' => -0.02], 115, false, 'Смягчает рывки и помогает удерживать линию движения.', 'Softens sudden pulls and supports a steady running line.'],
        ['canicross_running_belt', 'Беговой пояс', 'Running belt', 'handler', ['canicross'], 'performance', ['small', 'medium', 'large'], ['stamina' => 0.04, 'precision' => -0.02], 120, false, 'Удобное распределение тяги на длинном отрезке.', 'Comfortably distributes pull on a long section.'],
        ['canicross_compact_harness', 'Компактная беговая шлейка', 'Compact running harness', 'body', ['canicross'], 'performance', ['small', 'medium'], ['pace' => 0.08, 'stamina' => -0.05], 200, true, 'Для короткого быстрого отрезка; расход сил выше.', 'Supports a short fast section at greater energy cost.'],
    ];

    /** @return list<string> */
    public static function requiredSlots(string $discipline): array
    {
        return $discipline === 'canicross' ? self::REQUIRED_SLOTS : [];
    }

    /**
     * Negative equipment IDs are local to a virtual runner's snapshot.
     *
     * @return list<Gear>
     */
    public static function forSize(string $size): array
    {
        $gear = [];
        foreach (self::CATALOGUE as $index => [, $ru, $en, $slot, , $phase, $sizes, $modifiers]) {
            if (! isset($gear[$slot]) && in_array($size, $sizes, true)) {
                $gear[$slot] = [
                    'id' => -($index + 1), 'name' => ['ru' => $ru, 'en' => $en],
                    'slot' => $slot, 'phase' => $phase, 'modifiers' => $modifiers,
                ];
            }
        }

        return array_values($gear);
    }
}
