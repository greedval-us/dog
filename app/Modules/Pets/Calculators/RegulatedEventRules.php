<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\Enums\ExhibitionClass;
use InvalidArgumentException;

final class RegulatedEventRules
{
    private AgilityEntryRules $agility;

    private ExhibitionEntryRules $exhibitions;

    private NoseworkEntryRules $nosework;

    /** @param array<string, mixed> $balance */
    public function __construct(private array $balance)
    {
        $this->agility = new AgilityEntryRules($balance['regulations']['agility'] ?? []);
        $this->exhibitions = new ExhibitionEntryRules($balance['regulations']['shows'] ?? []);
        $this->nosework = new NoseworkEntryRules($balance['regulations']['nosework'] ?? []);
    }

    /** Regulation revisions are independent of the event simulator version. */
    public static function usesExpandedRegulation(int|string $version): bool
    {
        return (int) $version >= 2;
    }

    /** @return list<string> */
    public static function credentialVersions(int $throughVersion): array
    {
        return array_map(strval(...), range(1, $throughVersion));
    }

    /**
     * @param  array<string, mixed>  $regulation
     * @param  array<string, mixed>  $profile
     * @return list<array{key:string,labelKey:string,plan:array<string,mixed>,categoryKey:string,eligible:bool,reason:?string,timeLimitSeconds?:int}>
     */
    public function entryOptions(string $discipline, array $regulation, array $profile, int $ageMonths): array
    {
        $plans = match ($discipline) {
            'conformation' => array_map(fn (ExhibitionClass $class): array => ['exhibition_class' => $class->value], ExhibitionClass::cases()),
            'progeny', 'couple', 'breeders' => [[]],
            'agility' => $this->agility->plans(),
            'canicross' => [['sport_class' => 'canicross_open', 'handler_category' => 'open']],
            'nosework' => $this->nosework->plans($regulation),
            default => throw new InvalidArgumentException('Unknown regulated event discipline.'),
        };
        $options = [];
        foreach ($plans as $plan) {
            $plan['stages'] = array_fill(0, count($this->stages($discipline, $regulation, $plan)), 'balanced');
            $key = $plan['exhibition_class'] ?? $plan['sport_class'] ?? $discipline;
            if (isset($plan['program'])) {
                $key .= ':'.$plan['program'].(isset($plan['test_type']) ? ':'.$plan['test_type'] : '');
            }
            $reason = $this->ineligibility($discipline, $regulation, $profile, $ageMonths, $plan);
            $options[] = ['key' => $key, 'labelKey' => 'events.regulations.classes.'.($plan['exhibition_class'] ?? $plan['sport_class'] ?? $discipline),
                'plan' => $plan, 'categoryKey' => $this->division($discipline, $regulation, $profile, $plan), 'eligible' => $reason === null, 'reason' => $reason,
                ...($discipline === 'nosework' ? ['timeLimitSeconds' => $this->noseworkTimeLimit($regulation, $plan)] : [])];
        }

        return $options;
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     */
    public function noseworkTimeLimit(array $regulation, array $plan): int
    {
        return $this->nosework->timeLimit($regulation, $plan);
    }

    /** @return array<string, mixed> */
    public function simulationBalance(): array
    {
        $simulation = $this->balance['simulation'];
        unset($simulation['stage_weights'], $simulation['canicross_fault_seconds']);

        return $simulation;
    }

    /** @return array{simulation:array<string, mixed>,stage_weights:list<array<string, float>>, canicross_fault_seconds?:int} */
    public function simulationSettings(string $discipline): array
    {
        $simulation = $this->balance['simulation'];
        $settings = ['simulation' => $this->simulationBalance(), 'stage_weights' => $simulation['stage_weights'][$discipline]];
        if ($discipline === 'canicross') {
            $settings['canicross_fault_seconds'] = $simulation['canicross_fault_seconds'];
        }

        return $settings;
    }

    /**
     * @param  array<string,mixed>  $rules
     * @return array{careful:float,balanced:float,bold:float}
     */
    public function showPresentationMultipliers(array $rules): array
    {
        return $rules['simulation']['show_presentation'] ?? $this->balance['simulation']['show_presentation'];
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     * @return list<string>
     */
    public function stages(string $discipline, array $regulation, array $plan): array
    {
        return match ($discipline) {
            'conformation' => ['type', 'structure', 'movement'],
            'progeny' => ($regulation['format'] ?? '') === 'progeny_ring' ? ['type', 'uniformity', 'movement'] : ['type', 'uniformity', 'achievements'],
            'couple', 'breeders' => ['type', 'uniformity', 'movement'],
            'agility' => $this->agility->stages($regulation),
            'canicross' => ['start', 'course', 'finish'],
            'nosework' => $this->nosework->stages($regulation),
            default => throw new InvalidArgumentException('Unknown regulated event discipline.'),
        };
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     */
    public function minimumMonths(string $discipline, array $regulation, array $plan): int
    {
        return match ($discipline) {
            'agility' => $this->agility->minimumMonths($regulation),
            'canicross' => $this->balance['regulations']['canicross']['minimum_months'],
            'nosework' => $this->nosework->minimumMonths($plan),
            'conformation', 'progeny', 'couple', 'breeders' => $this->exhibitions->minimumMonths($discipline, $regulation, $plan),
            default => PHP_INT_MAX,
        };
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public function validPlan(string $discipline, array $regulation, array $profile, int $ageMonths, array $plan): bool
    {
        $validFields = match ($discipline) {
            'conformation', 'progeny', 'couple', 'breeders' => $this->exhibitions->validPlanFields($discipline, $profile, $plan),
            'agility' => $this->agility->validPlanFields($plan),
            'nosework' => $this->nosework->validPlanFields($regulation, $plan),
            'canicross' => array_diff(array_keys($plan), ['stages', 'sport_class', 'handler_category']) === []
                && is_string($plan['sport_class'] ?? null)
                && (! isset($plan['handler_category']) || is_string($plan['handler_category'])),
            default => false,
        };
        if (! $validFields) {
            return false;
        }
        $decisions = $plan['stages'] ?? null;
        if (! is_array($decisions) || ! array_is_list($decisions)
            || count($decisions) !== count($this->stages($discipline, $regulation, $plan))
            || count(array_filter($decisions, fn (mixed $decision): bool => is_string($decision) && in_array($decision, ['careful', 'balanced', 'bold'], true))) !== count($decisions)) {
            return false;
        }

        return $this->ineligibility($discipline, $regulation, $profile, $ageMonths, $plan) === null;
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public function division(string $discipline, array $regulation, array $profile, array $plan): string
    {
        return match ($discipline) {
            'conformation' => ($plan['exhibition_class'] ?? 'open').':breed-'.($profile['breed_id'] ?? 0).':'.($profile['sex'] ?? 'male'),
            'progeny' => 'progeny:breed-'.($profile['breed_id'] ?? 0),
            'couple', 'breeders' => $discipline.':breed-'.($profile['breed_id'] ?? 0),
            'agility' => ($plan['sport_class'] ?? 'agility_1').':'.$this->heightCategory($profile),
            'nosework' => ($plan['sport_class'] ?? 'nw_0').':'.($plan['program'] ?? 'pr1').(isset($plan['test_type']) ? ':'.$plan['test_type'] : ''),
            'canicross' => 'canicross_open:'.(self::usesExpandedRegulation($regulation['version'] ?? 1) && ($regulation['sportScope'] ?? '') === 'breed'
                ? 'breed-'.($profile['breed_id'] ?? 0) : ($profile['race_category'] ?? '4')).':'.($plan['handler_category'] ?? 'open'),
            default => throw new InvalidArgumentException('Unknown regulated event discipline.'),
        };
    }

    /** @return array{min:int,max:int} */
    public function offspringLimits(): array
    {
        return $this->exhibitions->offspringLimits();
    }

    public function allowsOffspringCount(int $count): bool
    {
        return $this->exhibitions->allowsOffspringCount($count);
    }

    /** @param array<string,mixed> $profile */
    public function heightCategory(array $profile): string
    {
        return $this->agility->heightCategory($profile);
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    private function ineligibility(string $discipline, array $regulation, array $profile, int $ageMonths, array $plan): ?string
    {
        $reason = 'events.regulations.unavailable.';
        if (self::usesExpandedRegulation($regulation['version'] ?? 1) && isset($regulation['breedId']) && $regulation['breedId'] !== ($profile['breed_id'] ?? null)) {
            return $reason.'breed';
        }
        if ($ageMonths < $this->minimumMonths($discipline, $regulation, $plan)) {
            return $reason.'age';
        }

        return match ($discipline) {
            'conformation', 'progeny', 'couple', 'breeders' => ExhibitionEntryRules::ineligibility($discipline, $regulation, $profile, $ageMonths, $plan),
            'agility' => $this->agility->ineligibility($regulation, $profile, $plan),
            'nosework' => $this->nosework->ineligibility($regulation, $profile, $plan),
            'canicross' => $this->canicrossIneligibility($regulation, $plan),
            default => throw new InvalidArgumentException('Unknown regulated event discipline.'),
        };
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     */
    private function canicrossIneligibility(array $regulation, array $plan): ?string
    {
        $reason = 'events.regulations.unavailable.';
        if (($plan['sport_class'] ?? '') !== 'canicross_open' || ($plan['handler_category'] ?? 'open') !== 'open') {
            return $reason.'class';
        }
        if (($regulation['system'] ?? 'rkf') !== 'rkf') {
            return $reason.'unsupported_format';
        }

        return null;
    }
}
