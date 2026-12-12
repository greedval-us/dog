<?php

namespace App\Modules\Pets\Calculators;

final readonly class SportProgression
{
    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private ChampionshipProgress $criteria) {}

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return array<string,mixed>
     */
    public function calculate(string $discipline, array $profile, array $credentials): array
    {
        $level = max(1, min(3, (int) ($profile['agility_level'] ?? 1)));
        $available = [$level];
        if ($discipline === 'agility') {
            foreach ($credentials as $credential) {
                if (in_array($credential['code'] ?? '', ['AGILITY_START', 'AGILITY_QUALIFICATION'], true)) {
                    $level = max($level, (int) ($credential['details']['level'] ?? 1));
                }
            }
            $available = [$level];
            if ($level < 3) {
                $receipts = array_values(array_filter($credentials, fn (array $credential): bool => ($credential['code'] ?? '') === 'AGILITY_QUALIFICATION'
                    && ($credential['details']['level'] ?? 0) === $level && ($credential['details']['format'] ?? '') === 'agility'
                    && ($credential['details']['faults'] ?? PHP_INT_MAX) <= $this->balance['regulations']['agility']['excellent_max_faults']));
                $clear = array_values(array_filter($receipts, fn (array $credential): bool => (float) $credential['details']['faults'] === 0.0));
                if ($this->criteria->meets($clear, 3, 2)) {
                    $level++;
                    $available = [$level];
                } elseif ($clear !== [] && $this->criteria->meets($receipts, 3, 2)) {
                    $available[] = $level + 1;
                }
            }
        }
        $levels = $profile['nosework_levels'] ?? ['pr1' => 0, 'pr2' => 0];
        $tests = $profile['nosework_tests'] ?? ['pr1' => [], 'pr2' => []];
        $nw0 = $profile['nosework_nw0_qualifications'] ?? ['pr1' => 0, 'pr2' => 0];
        foreach (['pr1', 'pr2'] as $program) {
            $tests[$program] ??= [];
            $levels[$program] ??= 0;
            $nw0[$program] ??= 0;
            foreach ($credentials as $credential) {
                if (($credential['details']['program'] ?? '') !== $program) {
                    continue;
                }
                if (($credential['code'] ?? '') === 'NW_ODOR_TEST' && in_array($credential['details']['odor'] ?? '', $this->balance['regulations']['nosework']['odors'][$program], true)) {
                    $tests[$program][] = $credential['details']['odor'];
                }
                if (in_array($credential['code'] ?? '', ['NW_START', 'NW_CLASS_QUALIFICATION'], true)) {
                    $started = $credential['details']['level'] ?? 'nw_0';
                    $levels[$program] = max($levels[$program], $started === 'nw_v' ? 1 : (int) substr($started, -1));
                }
            }
            $tests[$program] = array_values(array_unique($tests[$program]));
            $qualifications = array_values(array_filter($credentials, fn (array $credential): bool => ($credential['code'] ?? '') === 'NW_CLASS_QUALIFICATION'
                && ($credential['details']['program'] ?? '') === $program
                && ($credential['details']['qualified_categories'] ?? 0) >= $this->balance['regulations']['nosework']['qualification_categories']));
            $nw0Receipts = array_filter($qualifications, fn (array $credential): bool => ($credential['details']['level'] ?? '') === 'nw_0');
            $nw0[$program] = max($nw0[$program], count(array_unique(array_column($nw0Receipts, 'entry_id'))));
            for ($current = $levels[$program]; $current < 3; $current++) {
                $receipts = array_filter($qualifications, fn (array $credential): bool => ($credential['details']['level'] ?? '') === 'nw_'.$current);
                $nextClass = 'nw_'.($current + 1);
                $requiredOdors = array_slice($this->balance['regulations']['nosework']['odors'][$program], 0, $this->balance['regulations']['nosework']['required_odors'][$nextClass]);
                if (count(array_unique(array_column($receipts, 'entry_id'))) < $this->balance['regulations']['nosework']['advancement_events']
                    || count(array_intersect($requiredOdors, $tests[$program])) !== count($requiredOdors)) {
                    break;
                }
                $levels[$program] = $current + 1;
            }
        }

        return ['agility_level' => $level, 'agility_available_levels' => $available, 'agility_highest_started' => $level,
            'nosework_levels' => $levels, 'nosework_tests' => $tests, 'nosework_nw0_qualifications' => $nw0];
    }
}
