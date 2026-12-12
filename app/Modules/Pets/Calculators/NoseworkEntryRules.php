<?php

namespace App\Modules\Pets\Calculators;

use InvalidArgumentException;

final class NoseworkEntryRules
{
    /** @param array<string, mixed> $rules */
    public function __construct(private array $rules) {}

    /**
     * @param  array<string,mixed>  $regulation
     * @return list<array<string,mixed>>
     */
    public function plans(array $regulation): array
    {
        $plans = [];
        foreach ($this->rules['odors'] as $program => $odors) {
            if (($regulation['format'] ?? '') === 'odor_test') {
                foreach ($odors as $odor) {
                    $plans[] = ['sport_class' => 'nw_test', 'program' => $program, 'test_type' => $odor];
                }
            } else {
                foreach (array_keys($this->rules['required_odors']) as $class) {
                    $plans[] = ['sport_class' => $class, 'program' => $program];
                }
            }
        }

        return $plans;
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     */
    public function timeLimit(array $regulation, array $plan): int
    {
        $class = ($regulation['format'] ?? '') === 'odor_test' ? 'nw_test' : ($plan['sport_class'] ?? 'nw_0');
        $limit = $this->rules['time_limits'][$class] ?? null;
        if (! is_int($limit) || $limit < 1) {
            throw new InvalidArgumentException('Unknown nosework search time limit.');
        }

        return $limit;
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public function ineligibility(array $regulation, array $profile, array $plan): ?string
    {
        $reason = 'events.regulations.unavailable.';
        $class = $plan['sport_class'] ?? '';
        $program = $plan['program'] ?? '';
        $odors = $this->rules['odors'][$program] ?? null;
        if ($odors === null) {
            return $reason.'program';
        }
        if (($regulation['format'] ?? '') === 'odor_test') {
            return $class === 'nw_test' && in_array($plan['test_type'] ?? '', $odors, true) ? null : $reason.'odor';
        }
        $required = $this->rules['required_odors'][$class] ?? null;
        if ($required === null || count(array_intersect(array_slice($odors, 0, $required), $profile['nosework_tests'][$program] ?? [])) !== $required) {
            return $reason.'odor';
        }
        $level = (int) ($profile['nosework_levels'][$program] ?? 0);
        if ($class === 'nw_v') {
            if (($profile['nosework_nw0_qualifications'][$program] ?? 0) < $this->rules['veteran_qualifications']) {
                return $reason.'qualification';
            }
        } elseif ($class !== 'nw_'.$level) {
            return $reason.'qualification';
        }

        return null;
    }
}
