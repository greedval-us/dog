<?php

namespace App\Modules\Pets\Calculators;

/** @phpstan-type ExchangeRule array{counts:array<string,int>,judges:int,regions:int,distinct_events?:bool} */
final class SportChampionshipProof
{
    private const array DIRECT_TITLES = ['SPORT_CH_RUS', 'SPORT_CH_RKF', 'SPORT_CUP_RUS'];

    /**
     * @param  list<array<string,mixed>>  $available
     * @param  ExchangeRule  $rule
     * @return array{pool:list<array<string,mixed>>,proof:list<array<string,mixed>>}
     */
    public function matchRule(array $available, array $rule): array
    {
        $pool = $this->poolForRule($available, $rule);

        return [
            'pool' => $pool,
            'proof' => $this->select($pool, $rule['counts'], $rule['judges'], $rule['regions'], distinctEvents: $rule['distinct_events'] ?? true),
        ];
    }

    /** @param list<array<string,mixed>> $pool
     * @param  ExchangeRule  $rule
     * @return list<array<string,mixed>>
     */
    private function poolForRule(array $pool, array $rule): array
    {
        return array_values(array_filter($pool, fn (array $credential): bool => isset($rule['counts'][$this->requiredCode($credential['code'], $rule['counts'])])
            && ($credential['kind'] ?? '') === (str_starts_with($credential['code'], 'SPORT_') ? 'championship' : 'certificate')
            && ($rule['judges'] === 0 || trim((string) ($credential['judgeId'] ?? '')) !== '')
            && (! str_starts_with($credential['code'], 'REG_') || (RegulatedEventRules::usesExpandedRegulation($credential['regulation_version'] ?? 1) && $credential['region'] !== ''))));
    }

    /** @param list<string> $codes
     * @return list<string>
     */
    public function acceptedCodes(array $codes): array
    {
        $accepted = [];
        foreach ($codes as $code) {
            $accepted = [...$accepted, ...($code === 'SPORT_NATIONAL_DIRECT_PROOF' ? self::DIRECT_TITLES : [$code])];
        }

        return array_values(array_unique($accepted));
    }

    /**
     * @param  list<array<string,mixed>>  $pool
     * @param  array<string,int>  $required
     * @param  list<array<string,mixed>>  $selected
     * @return list<array<string,mixed>>
     */
    private function select(array $pool, array $required, int $judges = 0, int $regions = 0, array $selected = [], int $offset = 0, bool $distinctEvents = true): array
    {
        $remaining = array_sum($required);
        if ($remaining === 0) {
            return $this->distinct($selected, 'judgeId') >= $judges && $this->distinct($selected, 'region') >= $regions ? $selected : [];
        }
        if ($this->distinct($selected, 'judgeId') + $remaining < $judges || $this->distinct($selected, 'region') + $remaining < $regions) {
            return [];
        }
        $events = $distinctEvents ? array_column($selected, 'entry_id') : [];
        $sources = array_column($selected, 'title_id');
        $candidates = [];
        $counts = [];
        foreach ($pool as $index => $credential) {
            $code = $this->requiredCode($credential['code'], $required);
            if ($index < $offset || ($required[$code] ?? 0) < 1 || in_array($credential['entry_id'], $events, true) || in_array($credential['title_id'], $sources, true)
                || ($judges > 0 && trim((string) ($credential['judgeId'] ?? '')) === '')) {
                continue;
            }
            $candidates[$index] = $credential;
            $counts[$code] = ($counts[$code] ?? 0) + 1;
        }
        foreach ($required as $code => $count) {
            if (($counts[$code] ?? 0) < $count) {
                return [];
            }
        }
        if (count(array_unique(array_column($candidates, $distinctEvents ? 'entry_id' : 'title_id'))) < $remaining
            || $this->distinct([...$selected, ...array_values($candidates)], 'judgeId') < $judges
            || $this->distinct([...$selected, ...array_values($candidates)], 'region') < $regions
            || ! $this->canCoverJudgesAndRegions($selected, array_values($candidates), $judges, $regions, $remaining)) {
            return [];
        }
        foreach ($candidates as $index => $credential) {
            $next = $required;
            $next[$this->requiredCode($credential['code'], $required)]--;
            $proof = $this->select($pool, $next, $judges, $regions, [...$selected, $credential], $index + 1, $distinctEvents);
            if ($proof !== []) {
                return $proof;
            }
        }

        return [];
    }

    /**
     * @param  list<array<string,mixed>>  $selected
     * @param  list<array<string,mixed>>  $candidates
     */
    private function canCoverJudgesAndRegions(array $selected, array $candidates, int $judges, int $regions, int $remaining): bool
    {
        $neededJudges = max(0, $judges - $this->distinct($selected, 'judgeId'));
        $neededRegions = max(0, $regions - $this->distinct($selected, 'region'));
        $requiredPairs = $neededJudges + $neededRegions - $remaining;
        if ($requiredPairs <= 0 || $neededJudges === 0 || $neededRegions === 0) {
            return true;
        }
        $knownJudges = array_fill_keys(array_column($selected, 'judgeId'), true);
        $knownRegions = array_fill_keys(array_column($selected, 'region'), true);
        $edges = [];
        foreach ($candidates as $credential) {
            $judge = trim((string) ($credential['judgeId'] ?? ''));
            $region = trim((string) ($credential['region'] ?? ''));
            if ($judge !== '' && $region !== '' && ! isset($knownJudges[$judge]) && ! isset($knownRegions[$region])) {
                $edges['judge:'.$judge]['region:'.$region] = true;
            }
        }
        $matched = [];
        foreach (array_keys($edges) as $judge) {
            $visited = [];
            if ($this->matchRegion($judge, $edges, $matched, $visited) && count($matched) >= $requiredPairs) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string,array<string,true>>  $edges
     * @param  array<string,string>  $matched
     * @param  array<string,true>  $visited
     */
    private function matchRegion(string $judge, array $edges, array &$matched, array &$visited): bool
    {
        foreach (array_keys($edges[$judge] ?? []) as $region) {
            if (isset($visited[$region])) {
                continue;
            }
            $visited[$region] = true;
            if (! isset($matched[$region]) || $this->matchRegion($matched[$region], $edges, $matched, $visited)) {
                $matched[$region] = $judge;

                return true;
            }
        }

        return false;
    }

    /** @param array<string,int> $required */
    public function requiredCode(string $code, array $required): string
    {
        return isset($required['SPORT_NATIONAL_DIRECT_PROOF']) && in_array($code, self::DIRECT_TITLES, true)
            ? 'SPORT_NATIONAL_DIRECT_PROOF' : $code;
    }

    /** @param list<array<string,mixed>> $credentials */
    public function distinct(array $credentials, string $key): int
    {
        return count(array_unique(array_filter(array_map(fn (array $credential): string => trim((string) ($credential[$key] ?? '')), $credentials), fn (string $value): bool => $value !== '')));
    }
}
