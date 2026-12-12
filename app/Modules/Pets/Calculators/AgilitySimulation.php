<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\GameEventProtocol;
use InvalidArgumentException;

/** @phpstan-import-type Gear from GameEventProtocol */
final class AgilitySimulation
{
    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private GameEventPerformance $performance) {}

    /**
     * @param  array<string,mixed>  $rules
     * @return array{faults:float,eliminated:bool,grade:string}
     */
    public function finish(int $penalties, int $refusals, float $elapsed, array $rules): array
    {
        $faults = (float) ($penalties * $this->balance['fault_points']);
        $eliminated = $refusals >= 3 || $elapsed > ($rules['time_limit'] ?? PHP_INT_MAX);
        if (! $eliminated && isset($rules['standard_course_time'])) {
            $faults += max(0.0, $elapsed - $rules['standard_course_time']);
        }

        return ['faults' => $faults, 'eliminated' => $eliminated, 'grade' => $this->grade($faults, $eliminated)];
    }

    private function grade(float $faults, bool $eliminated): string
    {
        return match (true) {
            $eliminated => 'eliminated',
            $faults <= $this->balance['excellent_max_faults'] => 'excellent',
            $faults <= $this->balance['very_good_max_faults'] => 'very_good',
            $faults <= $this->balance['good_max_faults'] => 'good',
            default => 'ungraded',
        };
    }

    /** @param list<Gear> $gear
     * @return array{precision:float,stamina:float,pace:float,focus:float}
     */
    public function warmupModifiers(array $gear): array
    {
        $modifiers = ['precision' => 0.0, 'stamina' => 0.0, 'pace' => 0.0, 'focus' => 0.0];
        foreach ($gear as $item) {
            if ($item['phase'] !== 'preparation') {
                continue;
            }
            foreach ($modifiers as $metric => $value) {
                $modifiers[$metric] += $item['modifiers'][$metric] ?? 0;
            }
        }

        return $this->performance->modifiers($modifiers);
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @param  list<float>  $draws
     * @param  callable(string, array<string,mixed>, array<string,mixed>, array<string,mixed>, list<float>):array<string,mixed>  $simulate
     * @return array<string,mixed>
     */
    public function combined(array $snapshot, array $plan, array $rules, array $draws, callable $simulate): array
    {
        if (($rules['regulation']['system'] ?? 'rkf') !== 'rkf' || ! is_array($rules['stages'] ?? null) || count($rules['stages']) !== 6
            || ! is_array($plan['stages'] ?? null) || ! array_is_list($plan['stages']) || count($plan['stages']) !== 6 || count($draws) < 12) {
            throw new InvalidArgumentException('A national combined event requires two complete courses.');
        }
        $legs = [];
        $stages = [];
        foreach (['agility', 'jumping'] as $index => $format) {
            $leg = $simulate('agility', $snapshot, [...$plan, 'stages' => array_slice($plan['stages'], $index * 3, 3)], [
                ...$rules, 'stages' => ['opening', 'technical', 'finish'], 'regulation' => [...$rules['regulation'], 'format' => $format],
            ], array_slice($draws, $index * 6, 6));
            $legs[$format] = $leg;
            foreach ($leg['stages'] as $stage) {
                $stages[] = [...$stage, 'key' => $format.'_'.$stage['key'], 'course' => $format];
            }
        }
        $faults = round($legs['agility']['total_faults'] + $legs['jumping']['total_faults'], 2);
        $time = round($legs['agility']['time'] + $legs['jumping']['time'], 2);
        $eliminated = $legs['agility']['eliminated'] || $legs['jumping']['eliminated'];

        return [
            'version' => RegulatedEventSimulator::VERSION, 'score' => -$time, 'time' => $time,
            'penalties' => $legs['agility']['penalties'] + $legs['jumping']['penalties'], 'total_faults' => $faults,
            'eliminated' => $eliminated, 'qualified' => ! $eliminated,
            'grade' => $this->grade($faults, $eliminated),
            'legs' => $legs, 'stages' => $stages, 'preparation' => $legs['agility']['preparation'],
        ];
    }
}
