<?php

namespace App\Modules\Pets\Calculators;

/**
 * @phpstan-type Targets list<array<string,mixed>>
 * @phpstan-type Dependencies array<string,list<Targets>>
 */
final readonly class TitleRecommendationTargets
{
    private const array ADVANCED_SPORT_AWARDS = [
        'CACAg', 'CACAg_BREED', 'REG_CACAg', 'CACIAG', 'CACNW', 'CACNW_BREED', 'REG_CACNW',
        'SPORT_CH_RUS', 'SPORT_CUP_RUS', 'SPORT_CH_RKF', 'SPORT_BREED_RKF',
    ];

    /** @var array<string,Dependencies> */
    private array $dependencies;

    /** @param list<array<string,mixed>> $goals */
    public function __construct(array $goals)
    {
        $dependencies = [];
        foreach ($goals as $goal) {
            foreach ($goal['paths'] as $path) {
                $dependencies[$goal['discipline']][$goal['code']][] = $path['targets'];
            }
        }
        $this->dependencies = $dependencies;
    }

    /**
     * @param  Targets  $targets
     * @return Targets
     */
    public function expand(string $discipline, array $targets): array
    {
        return $this->expandTargets($targets, $this->dependencies[$discipline] ?? []);
    }

    /**
     * @param  Targets  $targets
     * @param  array<string,mixed>  $profile
     * @return Targets
     */
    public function qualifications(string $discipline, array $targets, array $profile): array
    {
        if (! in_array($discipline, ['agility', 'nosework'], true) || ! $this->requiresAdvancedClass($targets)) {
            return [];
        }
        if ($discipline === 'agility' && ! in_array(3, $profile['agility_available_levels'] ?? [1], true)) {
            return [['codes' => ['AGILITY_QUALIFICATION'], 'prerequisite' => true, 'profile' => $profile]];
        }
        if ($discipline === 'nosework' && max($profile['nosework_levels'] ?? [0]) < 3) {
            return [['codes' => ['NW_ODOR_TEST', 'NW_CLASS_QUALIFICATION'], 'prerequisite' => true, 'profile' => $profile]];
        }

        return [];
    }

    /** @param Targets $targets */
    private function requiresAdvancedClass(array $targets): bool
    {
        foreach ($targets as $target) {
            if (array_intersect($target['codes'], self::ADVANCED_SPORT_AWARDS) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Targets  $targets
     * @param  Dependencies  $dependencies
     * @param  list<string>  $visited
     * @return Targets
     */
    private function expandTargets(array $targets, array $dependencies, array $visited = []): array
    {
        $expanded = $targets;
        foreach ($targets as $target) {
            foreach ($target['codes'] as $code) {
                if (in_array($code, $visited, true)) {
                    continue;
                }
                foreach ($dependencies[$code] ?? [] as $dependency) {
                    foreach ($this->expandTargets($dependency, $dependencies, [...$visited, $code]) as $leaf) {
                        $expanded[] = [
                            ...$leaf, ...array_diff_key($target, ['codes' => true, 'via' => true]),
                            'excludeRegions' => array_values(array_unique([...($target['excludeRegions'] ?? []), ...($leaf['excludeRegions'] ?? [])])),
                            'excludeJudges' => array_values(array_unique([...($target['excludeJudges'] ?? []), ...($leaf['excludeJudges'] ?? [])])),
                            'via' => $code,
                        ];
                    }
                }
            }
        }

        return $expanded;
    }
}
