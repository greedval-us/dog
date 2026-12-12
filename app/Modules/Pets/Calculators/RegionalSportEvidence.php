<?php

namespace App\Modules\Pets\Calculators;

final readonly class RegionalSportEvidence
{
    /** @var list<array<string,mixed>> */
    public array $sources;

    /** @var list<array<string,mixed>> */
    public array $history;

    /** @var array<int,true> */
    public array $consumed;

    /** @var list<array<string,mixed>> */
    public array $available;

    /** @var list<string> */
    public array $held;

    /** @param list<array<string,mixed>> $credentials */
    public function __construct(string $discipline, array $credentials, public int $at)
    {
        $this->sources = array_values(array_filter($credentials, fn (array $credential): bool => ($credential['discipline'] ?? '') === $discipline));
        $history = array_values(array_filter($this->sources, fn (array $credential): bool => (int) ($credential['awarded_at'] ?? PHP_INT_MAX) <= $at));
        usort($history, fn (array $first, array $second): int => [$first['awarded_at'], $first['entry_id'], $first['title_id'] ?? 0] <=> [$second['awarded_at'], $second['entry_id'], $second['title_id'] ?? 0]);
        $this->history = $history;
        $this->consumed = $this->consumedIds($history);
        $this->available = $this->available($history, $this->consumed);
        $this->held = array_column(array_filter($history, fn (array $credential): bool => ($credential['kind'] ?? '') === 'championship'), 'code');
    }

    /** @param list<array<string,mixed>> $history
     * @param  array<int,true>  $consumed
     * @return list<array<string,mixed>>
     */
    private function available(array $history, array $consumed): array
    {
        $available = [];
        foreach ($history as $credential) {
            $id = (int) ($credential['title_id'] ?? 0);
            if ($id <= 0 || (int) ($credential['entry_id'] ?? 0) <= 0 || isset($consumed[$id])) {
                continue;
            }
            $credential['region'] = $this->region($credential);
            $available[] = $credential;
        }

        return $available;
    }

    /**
     * @param  list<array<string,mixed>>  $history
     * @return array<int,true>
     */
    private function consumedIds(array $history): array
    {
        $consumed = [];
        foreach ($history as $credential) {
            if (in_array('sport_exchange', $credential['details']['used_for'] ?? [], true)) {
                $consumed[(int) ($credential['title_id'] ?? 0)] = true;
            }
            if (($credential['kind'] ?? '') === 'championship' && RegulatedEventRules::usesExpandedRegulation($credential['regulation_version'] ?? 1)
                && (($credential['details']['proof_purpose'] ?? '') === 'sport_exchange' || (int) ($credential['details']['policy_version'] ?? 1) === 2)) {
                foreach ($credential['details']['credential_title_ids'] ?? [] as $id) {
                    $consumed[(int) $id] = true;
                }
            }
        }

        return $consumed;
    }

    /** @param array<string,mixed> $credential */
    public function region(array $credential): string
    {
        $region = ($credential['code'] ?? '') === 'SPORT_REGIONAL_CH'
            ? ($credential['details']['region'] ?? $credential['region'] ?? '')
            : ($credential['region'] ?? '');

        return mb_strtolower(trim((string) $region));
    }
}
