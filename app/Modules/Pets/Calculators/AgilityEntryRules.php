<?php

namespace App\Modules\Pets\Calculators;

final readonly class AgilityEntryRules
{
    /** @param array<string,mixed> $rules */
    public function __construct(private array $rules) {}

    /** @return list<array{sport_class:string}> */
    public function plans(): array
    {
        return array_map(static fn (int $level): array => ['sport_class' => 'agility_'.$level], [1, 2, 3]);
    }

    /** @param array<string,mixed> $plan */
    public function validPlanFields(array $plan): bool
    {
        return array_diff(array_keys($plan), ['stages', 'sport_class']) === []
            && is_string($plan['sport_class'] ?? null);
    }

    /** @param array<string,mixed> $regulation */
    public static function isCombined(array $regulation): bool
    {
        return RegulatedEventRules::usesExpandedRegulation($regulation['version'] ?? 1)
            && ($regulation['format'] ?? '') === 'agility_combined';
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @return list<string>
     */
    public function stages(array $regulation): array
    {
        return self::isCombined($regulation) && ($regulation['system'] ?? 'rkf') === 'rkf'
            ? ['agility_opening', 'agility_technical', 'agility_finish', 'jumping_opening', 'jumping_technical', 'jumping_finish']
            : ['opening', 'technical', 'finish'];
    }

    /** @param array<string,mixed> $regulation */
    public function minimumMonths(array $regulation): int
    {
        return $this->rules[($regulation['system'] ?? 'rkf') === 'fci' ? 'international_months' : 'national_months'];
    }

    /** @param array<string,mixed> $profile */
    public function heightCategory(array $profile): string
    {
        if (is_numeric($profile['height_cm'] ?? null) && $profile['height_cm'] > 0) {
            foreach ($this->rules['height_boundaries'] as $category => $height) {
                if ($profile['height_cm'] < $height) {
                    return $category;
                }
            }

            return 'L';
        }

        return in_array($profile['height_category'] ?? '', ['S', 'M', 'I', 'L'], true) ? $profile['height_category'] : 'L';
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public function ineligibility(array $regulation, array $profile, array $plan): ?string
    {
        $level = (int) ($profile['agility_level'] ?? 1);
        $available = $profile['agility_available_levels'] ?? [$level];
        $class = $plan['sport_class'] ?? '';
        if (! in_array($class, array_map(static fn (int $value): string => 'agility_'.$value, $available), true)) {
            return 'events.regulations.unavailable.qualification';
        }
        if (($regulation['system'] ?? '') === 'fci' && (! ($profile['recognized_fci'] ?? false) || ! ($profile['registered'] ?? false))) {
            return 'events.regulations.unavailable.registry';
        }

        return null;
    }
}
