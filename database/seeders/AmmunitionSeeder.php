<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ShopDelivery;
use App\Models\ShopOffer;
use App\Modules\Inventory\Calculators\AmmunitionSupplyRules;
use App\Modules\Inventory\Calculators\CompetitionAmmunitionRules;
use App\Modules\Inventory\CanicrossKit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * @phpstan-import-type Ammunition from CompetitionAmmunitionRules
 *
 * @phpstan-type CatalogueItem array{code:string, name:array{ru:string, en:string}, price:int, specialized:bool, competition:Ammunition, virtualId?:int}
 */
class AmmunitionSeeder extends Seeder
{
    private const array ALL_SIZES = ['small', 'medium', 'large'];

    public function run(CompetitionAmmunitionRules $rules, AmmunitionSupplyRules $supplies): void
    {
        DB::transaction(function () use ($rules, $supplies): void {
            $category = ItemCategory::query()->firstOrCreate(['code' => 'ammunition'], [
                'name' => ['ru' => 'Амуниция для выступлений', 'en' => 'Competition gear'],
                'sort_order' => 8, 'is_active' => true,
            ]);
            $at = CarbonImmutable::now(config('doglive.work_timezone'))->startOfSecond();
            foreach ($this->catalogue() as $index => $definition) {
                $code = $definition['code'];
                $specialized = $definition['specialized'];
                $supply = $supplies->supply($specialized);
                $metadata = $definition['competition'];
                if ($rules->metadata(['competition' => $metadata]) === null) {
                    throw new LogicException('Invalid ammunition catalogue entry: '.$code);
                }
                $item = Item::query()->firstOrCreate(['code' => $code], [
                    'item_category_id' => $category->id, 'name' => $definition['name'],
                    'description' => $metadata['description'], 'quality' => 5, 'usage_limit' => $supply['usageLimit'],
                    'characteristics' => ['competition' => $metadata], 'bonuses' => [], 'is_active' => true,
                ]);
                if (! $item->wasRecentlyCreated && $metadata['disciplines'] === ['conformation']) {
                    Item::query()->whereKey($item->id)
                        ->whereJsonContains('characteristics->competition->disciplines', 'progeny')
                        ->update(['characteristics->competition->disciplines' => ['conformation']]);
                }
                $anchor = $specialized ? $at->startOfWeek(1) : $at->startOfDay();
                $schedule = $supplies->schedule($at->getTimestamp(), $anchor->getTimestamp(), $supply['intervalHours']);
                $period = CarbonImmutable::createFromTimestampUTC($schedule['current']);
                $offer = ShopOffer::query()->firstOrCreate(['item_id' => $item->id, 'currency' => 'coins'], [
                    'price' => $definition['price'], 'stock' => $supply['stockTarget'], 'is_active' => true, 'sort_order' => 100 + $index,
                    'restock_interval_hours' => $supply['intervalHours'], 'restock_target' => $supply['stockTarget'],
                    'purchase_limit' => $supply['purchaseLimit'], 'last_restock_at' => $period,
                    'next_restock_at' => CarbonImmutable::createFromTimestampUTC($schedule['next']),
                ]);
                if ($offer->wasRecentlyCreated) {
                    ShopDelivery::query()->create([
                        'shop_offer_id' => $offer->id, 'scheduled_at' => $period,
                        'stock_before' => 0, 'stock_after' => $offer->stock,
                    ]);
                }
            }
        }, attempts: 3);
    }

    /** @return list<CatalogueItem> */
    private function catalogue(): array
    {
        return [...$this->agility(), ...$this->nosework(), ...$this->canicross(), ...$this->conformation()];
    }

    /** @return list<CatalogueItem> */
    private function agility(): array
    {
        return [
            [
                'code' => 'agility_light_collar', 'name' => ['ru' => 'Лёгкий ошейник для разминки', 'en' => 'Light warm-up collar'],
                'price' => 90, 'specialized' => false,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['pace' => 0.04, 'focus' => -0.02],
                    'description' => ['ru' => 'Свободное движение на разминке; требует спокойного управления.', 'en' => 'Free warm-up movement with less guidance.'],
                ],
            ],
            [
                'code' => 'agility_contact_collar', 'name' => ['ru' => 'Контактный ошейник', 'en' => 'Contact warm-up collar'],
                'price' => 95, 'specialized' => false,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.05, 'pace' => -0.03],
                    'description' => ['ru' => 'Помогает сосредоточиться перед стартом, замедляя темп разминки.', 'en' => 'Supports pre-start focus at a calmer warm-up pace.'],
                ],
            ],
            [
                'code' => 'agility_short_lead', 'name' => ['ru' => 'Короткий поводок для разминки', 'en' => 'Short warm-up lead'],
                'price' => 100, 'specialized' => false,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.05, 'stamina' => -0.02],
                    'description' => ['ru' => 'Точная отработка подхода к старту вместо свободного разгона.', 'en' => 'Rehearse a precise approach to the start with less free movement.'],
                ],
            ],
            [
                'code' => 'agility_reward_pouch', 'name' => ['ru' => 'Поясная сумка для поощрения', 'en' => 'Warm-up reward pouch'],
                'price' => 100, 'specialized' => false,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.04, 'precision' => -0.02],
                    'description' => ['ru' => 'Поддерживает мотивацию на разминке, но требует аккуратных команд.', 'en' => 'Supports warm-up motivation while requiring careful cues.'],
                ],
            ],
            [
                'code' => 'agility_soft_grip', 'name' => ['ru' => 'Поводок с мягкой петлёй', 'en' => 'Soft-grip warm-up lead'],
                'price' => 150, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.04, 'pace' => -0.02],
                    'description' => ['ru' => 'Спокойная экономная разминка перед длинной трассой.', 'en' => 'A relaxed warm-up conserves energy for a long course.'],
                ],
            ],
            [
                'code' => 'agility_precise_pouch', 'name' => ['ru' => 'Сумка для точного поощрения', 'en' => 'Precision reward pouch'],
                'price' => 165, 'specialized' => true,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.07, 'focus' => -0.04],
                    'description' => ['ru' => 'Удобна для точных коротких повторений перед стартом.', 'en' => 'Useful for precise short rehearsals before the start.'],
                ],
            ],
            [
                'code' => 'agility_cooling_wrap', 'name' => ['ru' => 'Охлаждающая попона для разминки', 'en' => 'Warm-up cooling wrap'],
                'price' => 180, 'specialized' => true,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => ['medium', 'large'],
                    'modifiers' => ['stamina' => 0.08, 'pace' => -0.04],
                    'description' => ['ru' => 'Помогает сберечь силы; снимается до выхода на трассу.', 'en' => 'Conserves energy and is removed before entering the course.'],
                ],
            ],
            [
                'code' => 'agility_settle_mat', 'name' => ['ru' => 'Подстилка для ожидания старта', 'en' => 'Pre-start settling mat'],
                'price' => 175, 'specialized' => true,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['agility'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.08, 'pace' => -0.04],
                    'description' => ['ru' => 'Спокойное ожидание уменьшает отвлечения и стартовый азарт.', 'en' => 'Calm waiting reduces distraction and initial excitement.'],
                ],
            ],
        ];
    }

    /** @return list<CatalogueItem> */
    private function nosework(): array
    {
        return [
            [
                'code' => 'nosework_y_harness', 'name' => ['ru' => 'Y-шлейка для поиска', 'en' => 'Y-shaped scent harness'],
                'price' => 110, 'specialized' => false,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.05, 'precision' => -0.03],
                    'description' => ['ru' => 'Даёт свободу обследования участка, сохраняя силы.', 'en' => 'Supports energy-saving exploration of the search area.'],
                ],
            ],
            [
                'code' => 'nosework_medium_line', 'name' => ['ru' => 'Поисковый поводок 3 м', 'en' => 'Three-metre search line'],
                'price' => 105, 'specialized' => false,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.05, 'pace' => -0.03],
                    'description' => ['ru' => 'Помогает последовательно обследовать небольшой участок.', 'en' => 'Supports systematic coverage of a small search area.'],
                ],
            ],
            [
                'code' => 'nosework_handler_belt', 'name' => ['ru' => 'Пояс для поискового поводка', 'en' => 'Search-line handler belt'],
                'price' => 110, 'specialized' => false,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.04, 'focus' => -0.02],
                    'description' => ['ru' => 'Ровное сопровождение собаки с меньшими лишними движениями.', 'en' => 'Supports steady handling with fewer unnecessary movements.'],
                ],
            ],
            [
                'code' => 'nosework_light_line', 'name' => ['ru' => 'Лёгкая поисковая стропа', 'en' => 'Light scent line'],
                'price' => 170, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => ['small', 'medium'],
                    'modifiers' => ['pace' => 0.07, 'precision' => -0.04],
                    'description' => ['ru' => 'Быстрое обследование открытого участка требует точной работы.', 'en' => 'Fast coverage of an open area requires precise handling.'],
                ],
            ],
            [
                'code' => 'nosework_steady_harness', 'name' => ['ru' => 'Шлейка для спокойного поиска', 'en' => 'Steady-search harness'],
                'price' => 175, 'specialized' => true,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.07, 'pace' => -0.04],
                    'description' => ['ru' => 'Поддерживает спокойный ритм среди отвлекающих запахов.', 'en' => 'Supports a calm rhythm among distracting scents.'],
                ],
            ],
            [
                'code' => 'nosework_long_line', 'name' => ['ru' => 'Поисковая стропа 5 м', 'en' => 'Five-metre search line'],
                'price' => 180, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['nosework'], 'phase' => 'performance', 'sizes' => ['medium', 'large'],
                    'modifiers' => ['pace' => 0.08, 'focus' => -0.05],
                    'description' => ['ru' => 'Больше свободы охвата, но сложнее удерживать внимание.', 'en' => 'Wider coverage makes maintaining focus more demanding.'],
                ],
            ],
            [
                'code' => 'nosework_marker_pouch', 'name' => ['ru' => 'Сумка для поискового поощрения', 'en' => 'Scent reward pouch'],
                'price' => 160, 'specialized' => true,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['nosework'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.08, 'stamina' => -0.04],
                    'description' => ['ru' => 'Предстартовые упражнения усиливают точность обозначения.', 'en' => 'Pre-start exercises support a precise indication.'],
                ],
            ],
            [
                'code' => 'nosework_waiting_mat', 'name' => ['ru' => 'Коврик для ожидания поиска', 'en' => 'Scent-search waiting mat'],
                'price' => 185, 'specialized' => true,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['nosework'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.09, 'pace' => -0.05],
                    'description' => ['ru' => 'Уменьшает предстартовое возбуждение и поспешные решения.', 'en' => 'Reduces pre-start excitement and rushed decisions.'],
                ],
            ],
        ];
    }

    /** @return list<CatalogueItem> */
    private function canicross(): array
    {
        return [
            ...CanicrossKit::CATALOGUE,
            [
                'code' => 'canicross_distance_harness', 'name' => ['ru' => 'Шлейка для длинной дистанции', 'en' => 'Distance running harness'],
                'price' => 225, 'specialized' => true,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => ['medium', 'large'],
                    'modifiers' => ['stamina' => 0.09, 'pace' => -0.05],
                    'description' => ['ru' => 'Сберегает силы при ровном темпе на длинной дистанции.', 'en' => 'Conserves energy at an even long-distance pace.'],
                ],
            ],
            [
                'code' => 'canicross_firm_line', 'name' => ['ru' => 'Упругая короткая потяжка', 'en' => 'Firm short running line'],
                'price' => 195, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.08, 'stamina' => -0.04],
                    'description' => ['ru' => 'Точный контроль поворотов требует больше работы.', 'en' => 'Precise control through turns requires more effort.'],
                ],
            ],
            [
                'code' => 'canicross_soft_line', 'name' => ['ru' => 'Мягкая амортизирующая потяжка', 'en' => 'Soft shock-absorbing line'],
                'price' => 195, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.08, 'precision' => -0.05],
                    'description' => ['ru' => 'Сглаживает смену тяги ценой менее резкого управления.', 'en' => 'Smooths changes in pull with less immediate steering.'],
                ],
            ],
            [
                'code' => 'canicross_support_belt', 'name' => ['ru' => 'Пояс с широкой опорой', 'en' => 'Wide-support running belt'],
                'price' => 210, 'specialized' => true,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.08, 'pace' => -0.04],
                    'description' => ['ru' => 'Помогает поддерживать согласованный ритм команды.', 'en' => 'Helps maintain a coordinated team rhythm.'],
                ],
            ],
            [
                'code' => 'canicross_ventilated_harness', 'name' => ['ru' => 'Вентилируемая беговая шлейка', 'en' => 'Ventilated running harness'],
                'price' => 230, 'specialized' => true,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['canicross'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.06, 'precision' => -0.02, 'pace' => 0.02],
                    'description' => ['ru' => 'Лёгкая конструкция для экономного ровного движения.', 'en' => 'A light construction supports economical steady movement.'],
                ],
            ],
            [
                'code' => 'canicross_cooling_coat', 'name' => ['ru' => 'Предстартовая охлаждающая попона', 'en' => 'Pre-start cooling coat'],
                'price' => 205, 'specialized' => true,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['canicross'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['stamina' => 0.09, 'focus' => -0.04],
                    'description' => ['ru' => 'Подготовка к дистанции с упором на сохранение сил.', 'en' => 'Prepares for the distance with an emphasis on energy conservation.'],
                ],
            ],
        ];
    }

    /** @return list<CatalogueItem> */
    private function conformation(): array
    {
        return [
            [
                'code' => 'show_nylon_lead', 'name' => ['ru' => 'Нейлоновая ринговка', 'en' => 'Nylon show lead'],
                'price' => 95, 'specialized' => false,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.04, 'pace' => -0.02],
                    'description' => ['ru' => 'Помогает выдержать траекторию и правильную стойку.', 'en' => 'Supports a consistent gait path and stance.'],
                ],
            ],
            [
                'code' => 'show_soft_collar', 'name' => ['ru' => 'Мягкий выставочный ошейник', 'en' => 'Soft show collar'],
                'price' => 90, 'specialized' => false,
                'competition' => [
                    'slot' => 'body', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.04, 'precision' => -0.02],
                    'description' => ['ru' => 'Спокойная подготовка к осмотру и смене позиций.', 'en' => 'Supports calm preparation for examination and positioning.'],
                ],
            ],
            [
                'code' => 'show_grooming_cloth', 'name' => ['ru' => 'Салфетка для подготовки шерсти', 'en' => 'Coat preparation cloth'],
                'price' => 95, 'specialized' => false,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.04, 'stamina' => -0.02],
                    'description' => ['ru' => 'Короткий уход помогает подготовить показ собаки.', 'en' => 'Brief grooming supports preparation for the presentation.'],
                ],
            ],
            [
                'code' => 'show_fine_lead', 'name' => ['ru' => 'Тонкая выставочная ринговка', 'en' => 'Fine show lead'],
                'price' => 160, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'performance', 'sizes' => ['small', 'medium'],
                    'modifiers' => ['pace' => 0.07, 'focus' => -0.04],
                    'description' => ['ru' => 'Даёт свободу движения, требуя спокойствия на осмотре.', 'en' => 'Allows free movement while requiring calm examination behaviour.'],
                ],
            ],
            [
                'code' => 'show_wide_lead', 'name' => ['ru' => 'Ринговка с широкой поддержкой', 'en' => 'Wide-support show lead'],
                'price' => 175, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'performance', 'sizes' => ['medium', 'large'],
                    'modifiers' => ['focus' => 0.08, 'pace' => -0.05],
                    'description' => ['ru' => 'Поддерживает спокойствие в ринге при более сдержанном движении.', 'en' => 'Supports ring composure at a more restrained gait.'],
                ],
            ],
            [
                'code' => 'show_precise_lead', 'name' => ['ru' => 'Ринговка для точного показа', 'en' => 'Precision presentation lead'],
                'price' => 190, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'performance', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.09, 'stamina' => -0.05],
                    'description' => ['ru' => 'Точные переходы между стойкой, осмотром и движением.', 'en' => 'Supports precise transitions between stance, examination and gait.'],
                ],
            ],
            [
                'code' => 'show_handler_pouch', 'name' => ['ru' => 'Выставочная сумка хендлера', 'en' => 'Show handler pouch'],
                'price' => 165, 'specialized' => true,
                'competition' => [
                    'slot' => 'handler', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.08, 'precision' => -0.04],
                    'description' => ['ru' => 'Подготовка внимания перед выходом к эксперту.', 'en' => 'Prepares attention before presentation to the judge.'],
                ],
            ],
            [
                'code' => 'show_coat_brush', 'name' => ['ru' => 'Мягкая щётка для ринга', 'en' => 'Soft ring preparation brush'],
                'price' => 155, 'specialized' => true,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['precision' => 0.07, 'pace' => -0.03],
                    'description' => ['ru' => 'Аккуратная подготовка показа без изменения породных качеств.', 'en' => 'Careful presentation preparation preserves breed characteristics.'],
                ],
            ],
            [
                'code' => 'show_settling_mat', 'name' => ['ru' => 'Выставочная подстилка ожидания', 'en' => 'Show waiting mat'],
                'price' => 180, 'specialized' => true,
                'competition' => [
                    'slot' => 'preparation', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['focus' => 0.09, 'pace' => -0.05],
                    'description' => ['ru' => 'Снижает суету при ожидании осмотра в незнакомой обстановке.', 'en' => 'Reduces restlessness while awaiting examination in unfamiliar surroundings.'],
                ],
            ],
            [
                'code' => 'show_warmup_lead', 'name' => ['ru' => 'Поводок для репетиции показа', 'en' => 'Presentation rehearsal lead'],
                'price' => 175, 'specialized' => true,
                'competition' => [
                    'slot' => 'line', 'disciplines' => ['conformation'], 'phase' => 'preparation', 'sizes' => self::ALL_SIZES,
                    'modifiers' => ['pace' => 0.08, 'precision' => -0.04],
                    'description' => ['ru' => 'Репетиция свободного движения перед выходом в ринг.', 'en' => 'Rehearses free movement before entering the ring.'],
                ],
            ],
        ];
    }
}
