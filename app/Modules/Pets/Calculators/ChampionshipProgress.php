<?php

namespace App\Modules\Pets\Calculators;

final class ChampionshipProgress
{
    /** @param list<string> $codes
     * @return array<string,mixed>
     */
    public function requirement(string $key, string $kind, int $current, int $required, array $codes = []): array
    {
        return ['key' => $key, 'kind' => $kind, 'current' => $current, 'required' => $required, 'met' => $current >= $required, 'codes' => $codes];
    }

    /** @param list<array<string,mixed>> $receipts
     * @param  list<string>  $codes
     * @return list<array<string,mixed>>
     */
    public function receiptRequirements(array $receipts, array $codes, int $count, int $judges = 0, int $countries = 0): array
    {
        $requirements = [$this->requirement('certificates', 'count', count(array_unique(array_column($receipts, 'entry_id'))), $count, $codes)];
        foreach (['judges' => ['judgeId', $judges], 'countries' => ['country', $countries]] as $key => [$field, $required]) {
            if ($required > 0) {
                $requirements[] = $this->requirement($key, 'distinct', $this->distinct($receipts, $field), $required);
            }
        }

        return $requirements;
    }

    /** @param array<string,mixed> $profile
     * @return list<array<string,mixed>>
     */
    public function profileRequirements(array $profile, string $system, bool $fullPedigree = true): array
    {
        $requirements = [$this->requirement('registered', 'document', (int) ($profile['registered'] ?? false), 1),
            $this->requirement('recognized_'.$system, 'document', (int) ($profile['recognized_'.$system] ?? false), 1)];
        if ($fullPedigree) {
            $requirements[] = $this->requirement('pedigree_complete', 'document', (int) ($profile['pedigree_complete'] ?? false), 1);
        }

        return $requirements;
    }

    /** @param list<array<string,mixed>> $receipts
     * @param  list<array<string,mixed>>  $requirements
     * @param  list<array<string,mixed>>  $targets
     * @param  list<array<string,mixed>>  $excluded
     * @return array<string,mixed>
     */
    public function path(string $key, array $receipts, array $requirements, array $targets, array $excluded = []): array
    {
        $ids = array_values(array_unique(array_map(fn (array $receipt): int => (int) $receipt['title_id'], array_filter($receipts, fn (array $receipt): bool => ($receipt['title_id'] ?? 0) > 0))));
        $ready = ! in_array(false, array_column($requirements, 'met'), true);

        return ['key' => $key, 'ready' => $ready, 'requirements' => $requirements,
            'proof_title_ids' => $ready ? $ids : [], 'available_title_ids' => $ids, 'excluded' => $excluded, 'targets' => $targets];
    }

    /** @param list<array<string,mixed>> $paths
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $awards
     * @return array<string,mixed>
     */
    public function goal(string $code, array $paths, array $profile, array $awards, string $scope = '', bool $repeatable = false, ?bool $achieved = null): array
    {
        $achieved ??= ! $repeatable && in_array($code, $profile['championships'] ?? [], true);
        $matching = array_values(array_filter($awards, fn (array $award): bool => $award['code'] === $code
            && ($scope === '' || ($award['scope_key'] ?? '') === $scope)));
        foreach ($paths as &$path) {
            if ($achieved || $matching === []) {
                if ($path['ready'] && ! $achieved) {
                    $path['requirements'][] = $this->requirement('compatible_evidence', 'compatible', 0, 1);
                }
                $path['ready'] = false;
                $path['proof_title_ids'] = [];
            } elseif ($path['ready']) {
                foreach ($matching as $award) {
                    if (($award['details']['exchange_path'] ?? 'standard') === $path['key']) {
                        $path['proof_title_ids'] = $award['details']['credential_title_ids'] ?? $path['proof_title_ids'];
                        break;
                    }
                }
            }
        }
        unset($path);

        return ['code' => $code, 'scope_key' => $scope, 'repeatable' => $repeatable, 'achieved' => $achieved, 'paths' => $paths];
    }

    /** @param list<array<string,mixed>> $receipts
     * @return array<string,mixed>
     */
    public function interval(array $receipts, int $required): array
    {
        $requirement = $this->requirement('interval', 'interval', $this->span($receipts), $required);
        $timestamps = array_column($receipts, 'awarded_at');
        if ($timestamps !== []) {
            $requirement['ready_at'] = min($timestamps) + $required;
        }

        return $requirement;
    }

    /** @param list<array<string,mixed>> $receipts
     * @return list<string>
     */
    public function values(array $receipts, string $key): array
    {
        return array_values(array_unique(array_filter(array_column($receipts, $key), fn (mixed $value): bool => is_string($value) && $value !== '')));
    }

    /** @param list<array<string,mixed>> $receipts
     * @param  list<string>  $codes
     * @return array<string,mixed>
     */
    public function target(array $receipts, array $codes, int $judges = 0, int $countries = 0): array
    {
        return ['codes' => $codes,
            'excludeJudges' => $this->distinct($receipts, 'judgeId') < $judges ? $this->values($receipts, 'judgeId') : [],
            'excludeCountries' => $this->distinct($receipts, 'country') < $countries ? $this->values($receipts, 'country') : []];
    }

    /** @param list<array<string,mixed>> $history
     * @param  list<array<string,mixed>>  $accepted
     * @param  list<string>  $codes
     * @param  list<int>  $usedIds
     * @return list<array<string,mixed>>
     */
    public function excluded(array $history, array $accepted, array $codes, int $validAfter = PHP_INT_MIN, array $usedIds = []): array
    {
        $ids = array_column($accepted, 'title_id');
        $excluded = [];
        foreach ($history as $receipt) {
            $id = (int) ($receipt['title_id'] ?? 0);
            if ($id <= 0 || ! in_array($receipt['code'], $codes, true) || in_array($id, $ids, true)) {
                continue;
            }
            $excluded[] = ['title_id' => $id, 'reason' => in_array($id, $usedIds, true) ? 'used' : (($receipt['awarded_at'] ?? 0) < $validAfter ? 'expired' : 'ineligible')];
        }

        return $excluded;
    }

    /** @param list<array<string,mixed>> $receipts */
    public function meets(array $receipts, int $count, int $judges, int $countries = 0): bool
    {
        return count(array_unique(array_column($receipts, 'entry_id'))) >= $count
            && $this->distinct($receipts, 'judgeId') >= $judges && $this->distinct($receipts, 'country') >= $countries;
    }

    /** @param list<array<string,mixed>> $receipts */
    public function distinct(array $receipts, string $key): int
    {
        return count($this->values($receipts, $key));
    }

    /** @param list<array<string,mixed>> $receipts */
    public function span(array $receipts): int
    {
        $timestamps = array_column($receipts, 'awarded_at');

        return $timestamps === [] ? 0 : max($timestamps) - min($timestamps);
    }
}
