<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\CareOption;
use App\Modules\Pets\Enums\CareRefusal;
use App\Modules\Pets\Enums\DogSize;
use App\Modules\Pets\Enums\PetActivity;
use App\Modules\Pets\Enums\PetState;
use InvalidArgumentException;

/**
 * @phpstan-type VariantBalance array{group: string, label: string, duration: int, cooldown: int, energy: int, items: array<string, int>, optional?: list<string>, effects: array<string, int>}
 * @phpstan-type CareBalance array{feeding_by_size: array<string, int>, minimum_needs: array<string, array<string, int>>, quality_bonuses: array<string, array{state: string, per_level: int, base_quality: int, max_quality: int}>, options: array<string, VariantBalance>}
 */
final class PetCareRules
{
    public const int MAX_ITEM_BONUS = 30;

    public const int MIN_TRAINING_NEED = 50;

    /** @param CareBalance $balance */
    public function __construct(private array $balance) {}

    /** @return list<string> */
    public function variants(): array
    {
        return array_keys($this->balance['options']);
    }

    /** @return list<string> */
    public function itemCategories(): array
    {
        $categories = [TrainingRules::EQUIPMENT_CATEGORY => true];
        foreach ($this->balance['options'] as $settings) {
            $categories += $settings['items'] + array_fill_keys($settings['optional'] ?? [], true);
        }

        return array_keys($categories);
    }

    /** @return array<string, CareOption> */
    public function options(DogSize $size): array
    {
        $options = [];
        foreach ($this->variants() as $variant) {
            $options[$variant] = $this->option($variant, $size);
        }

        return $options;
    }

    public function option(string $variant, DogSize $size): CareOption
    {
        $settings = $this->balance['options'][$variant] ?? throw new InvalidArgumentException('Unknown care action.');
        if ($variant === 'meal') {
            $settings['effects']['satiety'] = $this->balance['feeding_by_size'][$size->value];
        }

        return new CareOption(
            group: PetActivity::from($settings['group']), label: $settings['label'],
            duration: $settings['duration'], cooldown: $settings['cooldown'],
            energy: $settings['energy'], requirements: array_keys($settings['items']),
            uses: $settings['items'], effects: $settings['effects'],
            optional: $settings['optional'] ?? [],
        );
    }

    /** @param array<string, float> $states */
    public function unavailableCode(CareOption $option, array $states, float $energy, bool $hasStatusRecovery = false): ?CareRefusal
    {
        if ($option->group === PetActivity::Training && min($states['health'], $states['satiety'], $states['hydration']) < self::MIN_TRAINING_NEED) {
            return CareRefusal::TrainingNeeds;
        }

        if ($energy < $option->energy) {
            return CareRefusal::Energy;
        }

        foreach ($this->balance['minimum_needs'][$option->group->value] ?? [] as $state => $minimum) {
            if ($states[$state] < $minimum) {
                return CareRefusal::ActiveNeeds;
            }
        }

        $primary = match ($option->group) {
            PetActivity::Feed => isset($option->effects['satiety']) ? 'satiety' : 'hydration',
            PetActivity::Groom => 'cleanliness',
            PetActivity::Sleep => 'energy',
            default => null,
        };

        if ($option->group === PetActivity::Sleep && $states['health'] < 100) {
            return null;
        }

        return $primary !== null && $states[$primary] >= 100 && ! $hasStatusRecovery ? CareRefusal::NeedFull : null;
    }

    /** @param array<string, float> $states */
    public function unavailableReason(CareOption $option, array $states, float $energy, bool $hasStatusRecovery = false): ?string
    {
        return $this->unavailableCode($option, $states, $energy, $hasStatusRecovery)?->message();
    }

    /** @param array<string, int> $qualities
     * @param  array<string, int>  $bonuses
     * @return array<string, int>
     */
    public function effects(CareOption $option, array $qualities, array $bonuses = []): array
    {
        $effects = $option->effects;

        foreach ($qualities as $category => $quality) {
            foreach ($this->qualityBonus($category, $quality) as $state => $bonus) {
                $effects[$state] = ($effects[$state] ?? 0) + $bonus;
            }
        }

        foreach ($bonuses as $state => $bonus) {
            if (PetState::tryFrom($state) !== null) {
                $effects[$state] = ($effects[$state] ?? 0) + max(0, min(self::MAX_ITEM_BONUS, $bonus));
            }
        }

        return $effects;
    }

    /** @return array<string, int> */
    public function qualityBonus(string $category, int $quality): array
    {
        $bonus = $this->balance['quality_bonuses'][$category] ?? null;

        return $bonus === null ? [] : [
            $bonus['state'] => max(0, min($bonus['max_quality'], $quality) - $bonus['base_quality']) * $bonus['per_level'],
        ];
    }
}
