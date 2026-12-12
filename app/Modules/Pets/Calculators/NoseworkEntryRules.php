<?php

namespace App\Modules\Pets\Calculators;

use InvalidArgumentException;

final class NoseworkEntryRules
{
    public const string FIRST_PLACE = 'nw_first_place';

    public const string STANDARD_PLACEMENTS = 'nw_standard';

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
    public function validPlanFields(array $regulation, array $plan): bool
    {
        $odorTest = ($regulation['format'] ?? '') === 'odor_test';
        $fields = $odorTest ? ['stages', 'sport_class', 'program', 'test_type'] : ['stages', 'sport_class', 'program'];

        return array_diff(array_keys($plan), $fields) === []
            && is_string($plan['sport_class'] ?? null)
            && is_string($plan['program'] ?? null)
            && (! $odorTest || is_string($plan['test_type'] ?? null));
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @return list<string>
     */
    public function stages(array $regulation): array
    {
        if (($regulation['format'] ?? '') === 'odor_test') {
            return ['odor_test'];
        }
        $certificate = in_array($regulation['rank'] ?? '', ['certificate', 'championship', 'cup'], true);

        return $this->rules[$certificate ? 'certificate_categories' : 'regular_categories'];
    }

    /** @param array<string,mixed> $plan */
    public function minimumMonths(array $plan): int
    {
        return $this->rules['minimum_months'][$plan['sport_class'] ?? 'nw_0'] ?? PHP_INT_MAX;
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
