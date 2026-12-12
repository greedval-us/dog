<?php

namespace App\Modules\Pets\Calculators;

/** @phpstan-import-type ExchangeRule from SportChampionshipProof */
final readonly class RegionalSportProgress
{
    /** @var list<array<string,mixed>> */
    private array $registryRequirements;

    private bool $eligible;

    /** @param array<string,mixed> $profile */
    public function __construct(private RegionalSportEvidence $evidence, private SportChampionshipProof $proofs, array $profile)
    {
        $this->registryRequirements = array_map(fn (string $key): array => $this->requirement($key, 'document', (int) ($profile[$key] ?? false), 1), RegionalSportChampionships::REQUIRED_DOCUMENTS);
        $this->eligible = ! in_array(false, array_column($this->registryRequirements, 'met'), true);
    }

    /**
     * @param  ExchangeRule  $regionalRule
     * @param  array<int,ExchangeRule>  $nationalPaths
     * @param  ExchangeRule  $breedRule
     * @return list<array<string,mixed>>
     */
    public function goals(string $certificate, array $regionalRule, array $nationalPaths, array $breedRule): array
    {
        $regions = [];
        $regionalAchievements = [];
        foreach ($this->evidence->history as $credential) {
            if (! in_array($credential['code'], ['REG_'.$certificate, 'SPORT_REGIONAL_CH'], true)) {
                continue;
            }
            $region = $this->evidence->region($credential);
            if ($region !== '') {
                $regions[$region] = true;
                if ($credential['code'] === 'SPORT_REGIONAL_CH' && ($credential['kind'] ?? '') === 'championship') {
                    $regionalAchievements[$region] = true;
                }
            }
        }
        $regions = array_keys($regions);
        sort($regions, SORT_STRING);
        $goals = [['code' => 'SPORT_REGIONAL_CH', 'scope_key' => 'region:any', 'repeatable' => true, 'achieved' => false,
            'paths' => [$this->progressPath($regionalRule, 'regional_3_certificates', excludeRegions: $regions)]]];
        foreach ($regions as $region) {
            $goals[] = ['code' => 'SPORT_REGIONAL_CH', 'scope_key' => 'region:'.$region, 'repeatable' => true,
                'achieved' => isset($regionalAchievements[$region]),
                'paths' => [$this->progressPath($regionalRule, 'regional_3_certificates', $region)]];
        }
        $nationalAchieved = in_array('SPORT_NATIONAL_CH', $this->evidence->held, true);
        $paths = [];
        if (! $nationalAchieved) {
            foreach ($nationalPaths as $path => $rule) {
                $paths[] = $this->progressPath($rule, 'national_'.$path);
            }
        }
        $goals[] = ['code' => 'SPORT_NATIONAL_CH', 'scope_key' => '', 'repeatable' => false, 'achieved' => $nationalAchieved, 'paths' => $paths];
        $breedAchieved = in_array('SPORT_BREED_CH', $this->evidence->held, true);
        $goals[] = ['code' => 'SPORT_BREED_CH', 'scope_key' => '', 'repeatable' => false, 'achieved' => $breedAchieved,
            'paths' => $breedAchieved ? [] : [$this->progressPath($breedRule, 'breed_3_certificates')]];

        return $goals;
    }

    /**
     * @param  ExchangeRule  $rule
     * @param  list<string>  $excludeRegions
     * @return array<string,mixed>
     */
    private function progressPath(array $rule, string $key, ?string $region = null, array $excludeRegions = []): array
    {
        $codes = $this->proofs->acceptedCodes(array_keys($rule['counts']));
        $matchesRegion = fn (array $credential): bool => ($region === null || $this->evidence->region($credential) === $region)
            && ! in_array($this->evidence->region($credential), $excludeRegions, true);
        ['pool' => $pool, 'proof' => $proof] = $this->proofs->matchRule(array_values(array_filter($this->evidence->available, $matchesRegion)), $rule);
        $requirements = $this->registryRequirements;
        $deficient = [];
        foreach ($rule['counts'] as $code => $required) {
            $receipts = array_values(array_filter($pool, fn (array $credential): bool => $this->proofs->requiredCode($credential['code'], $rule['counts']) === $code));
            $current = count(array_unique(array_column($receipts, ($rule['distinct_events'] ?? true) ? 'entry_id' : 'title_id')));
            $requirements[] = $this->requirement('count:'.$code, 'count', $current, $required, $this->proofs->acceptedCodes([$code]));
            if ($current < $required) {
                $deficient = [...$deficient, ...$this->proofs->acceptedCodes([$code])];
            }
        }
        foreach (['judges' => 'judgeId', 'regions' => 'region'] as $requirement => $field) {
            if ($rule[$requirement] > 0) {
                $requirements[] = $this->requirement($requirement, 'distinct', $this->proofs->distinct($pool, $field), $rule[$requirement]);
            }
        }
        if ($proof === [] && count(array_filter($requirements, fn (array $requirement): bool => ! $requirement['met'])) === 0) {
            $requirements[] = $this->requirement('compatible_evidence', 'compatible', 0, 1);
        }
        $availableIds = array_map(fn (array $credential): int => (int) $credential['title_id'], $pool);
        $availableById = array_fill_keys($availableIds, true);
        $excluded = [];
        foreach ($this->evidence->sources as $source) {
            $id = (int) ($source['title_id'] ?? 0);
            if ($id <= 0 || ! in_array($source['code'] ?? '', $codes, true) || ! $matchesRegion($source) || isset($availableById[$id])) {
                continue;
            }
            $excluded[] = ['title_id' => $id, 'reason' => isset($this->evidence->consumed[$id]) && (int) ($source['awarded_at'] ?? PHP_INT_MAX) <= $this->evidence->at ? 'used' : 'ineligible'];
        }
        $ready = $proof !== [] && $this->eligible;
        $targets = [];
        if (! $ready && $this->eligible) {
            $target = ['codes' => array_values(array_unique($deficient === [] ? $codes : $deficient))];
            if ($region !== null) {
                $target['region'] = $region;
            }
            $knownRegions = array_values(array_unique(array_filter(array_column($pool, 'region'), fn (mixed $value): bool => is_string($value) && $value !== '')));
            $regionExclusions = $excludeRegions;
            if ($rule['regions'] > $this->proofs->distinct($pool, 'region')) {
                $regionExclusions = [...$regionExclusions, ...$knownRegions];
            }
            if ($regionExclusions !== []) {
                $target['excludeRegions'] = array_values(array_unique($regionExclusions));
            }
            if ($rule['judges'] > $this->proofs->distinct($pool, 'judgeId')) {
                $judges = array_values(array_unique(array_filter(array_column($pool, 'judgeId'), fn (mixed $value): bool => is_string($value) && $value !== '')));
                if ($judges !== []) {
                    $target['excludeJudges'] = $judges;
                }
            }
            $targets[] = $target;
        }

        return ['key' => $key, 'ready' => $ready, 'requirements' => $requirements,
            'proof_title_ids' => array_map(fn (array $credential): int => (int) $credential['title_id'], $proof),
            'available_title_ids' => $availableIds, 'excluded' => $excluded, 'targets' => $targets];
    }

    /** @param list<string> $codes
     * @return array<string,mixed>
     */
    private function requirement(string $key, string $kind, int $current, int $required, array $codes = []): array
    {
        $requirement = ['key' => $key, 'kind' => $kind, 'current' => min($current, $required), 'required' => $required, 'met' => $current >= $required];
        if ($codes !== []) {
            $requirement['codes'] = $codes;
        }

        return $requirement;
    }
}
