<?php

namespace App\Modules\Inventory;

use App\Modules\Pets\DTO\GameEventProtocol;

/** @phpstan-import-type Gear from GameEventProtocol */
final class CanicrossKit
{
    public const array REQUIRED_SLOTS = ['body', 'line', 'handler'];

    public const array CATALOGUE = [
        [
            'code' => 'canicross_y_harness', 'name' => ['ru' => 'Беговая Y-шлейка', 'en' => 'Running Y-harness'],
            'virtualId' => -1, 'price' => 120, 'specialized' => false,
            'competition' => [
                'slot' => 'body', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => ['medium', 'large'],
                'modifiers' => ['stamina' => 0.05, 'pace' => -0.03],
                'description' => ['ru' => 'Распределяет тягу для ровного экономного бега.', 'en' => 'Distributes pull for steady economical running.'],
            ],
        ],
        [
            'code' => 'canicross_elastic_line', 'name' => ['ru' => 'Беговая эластичная потяжка', 'en' => 'Elastic running line'],
            'virtualId' => -2, 'price' => 115, 'specialized' => false,
            'competition' => [
                'slot' => 'line', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => ['small', 'medium', 'large'],
                'modifiers' => ['precision' => 0.04, 'pace' => -0.02],
                'description' => ['ru' => 'Смягчает рывки и помогает удерживать линию движения.', 'en' => 'Softens sudden pulls and supports a steady running line.'],
            ],
        ],
        [
            'code' => 'canicross_running_belt', 'name' => ['ru' => 'Беговой пояс', 'en' => 'Running belt'],
            'virtualId' => -3, 'price' => 120, 'specialized' => false,
            'competition' => [
                'slot' => 'handler', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => ['small', 'medium', 'large'],
                'modifiers' => ['stamina' => 0.04, 'precision' => -0.02],
                'description' => ['ru' => 'Удобное распределение тяги на длинном отрезке.', 'en' => 'Comfortably distributes pull on a long section.'],
            ],
        ],
        [
            'code' => 'canicross_compact_harness', 'name' => ['ru' => 'Компактная беговая шлейка', 'en' => 'Compact running harness'],
            'virtualId' => -4, 'price' => 200, 'specialized' => true,
            'competition' => [
                'slot' => 'body', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => ['small', 'medium'],
                'modifiers' => ['pace' => 0.08, 'stamina' => -0.05],
                'description' => ['ru' => 'Для короткого быстрого отрезка; расход сил выше.', 'en' => 'Supports a short fast section at greater energy cost.'],
            ],
        ],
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
        foreach (self::CATALOGUE as $item) {
            $metadata = $item['competition'];
            $slot = $metadata['slot'];
            if (! in_array($size, $metadata['sizes'], true) || (isset($gear[$slot]) && $item['specialized'])) {
                continue;
            }

            $gear[$slot] = [
                'id' => $item['virtualId'], 'name' => $item['name'], 'slot' => $slot,
                'phase' => $metadata['phase'], 'modifiers' => $metadata['modifiers'],
            ];
        }

        return array_values($gear);
    }
}
