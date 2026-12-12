<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\GameEventProtocol;
use InvalidArgumentException;

/** @phpstan-import-type Preparation from GameEventProtocol */
final class RegulatedEventSimulator
{
    private const float SECOND_ERROR_MULTIPLIER = 0.4;

    private const float FATIGUE_TIME_PENALTY = 0.4;

    private const float MINIMUM_PACE = 0.4;

    public const VERSION = 3;

    public const SNAPSHOT_VERSION = GameEventProtocol::SNAPSHOT_VERSION;

    private AgilitySimulation $agility;

    private NoseworkSimulation $nosework;

    private RegulatedEventRules $regulations;

    private GroupRingSimulation $rings;

    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private GameEventPerformance $performance = new GameEventPerformance)
    {
        $regulations = new RegulatedEventRules($balance);
        $this->agility = new AgilitySimulation($balance['regulations']['agility'], $performance);
        $this->nosework = new NoseworkSimulation($balance['regulations']['nosework'], $regulations);
        $this->regulations = $regulations;
        $this->rings = new GroupRingSimulation($balance['simulation'], $performance, $regulations);
    }

    /**
     * @param  array<string,mixed>  $first
     * @param  array<string,mixed>  $second
     */
    public function compareResults(string $discipline, array $first, array $second, int $version = self::VERSION): int
    {
        if ($version !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported regulated calculation version.');
        }
        $eligible = (($second['qualified'] ?? ! $second['eliminated']) <=> ($first['qualified'] ?? ! $first['eliminated']));
        if ($eligible !== 0) {
            return $eligible;
        }

        return match ($discipline) {
            'agility' => (($first['total_faults'] ?? $first['penalties']) <=> ($second['total_faults'] ?? $second['penalties']))
                ?: ($first['time'] <=> $second['time'])
                ?: (isset($first['runoff'], $second['runoff'])
                    ? (($first['runoff']['total_faults'] <=> $second['runoff']['total_faults']) ?: ($first['runoff']['time'] <=> $second['runoff']['time'])) : 0),
            'nosework' => ($second['score'] <=> $first['score'])
                ?: (($second['found_all'] ?? false) <=> ($first['found_all'] ?? false))
                ?: ($first['time'] <=> $second['time'])
                ?: (($second['search_tiebreak_score'] ?? 0) <=> ($first['search_tiebreak_score'] ?? 0)),
            'canicross' => $first['time'] <=> $second['time'],
            'conformation', 'progeny', 'couple', 'breeders' => $second['score'] <=> $first['score'],
            default => throw new InvalidArgumentException('Unknown regulated discipline.'),
        };
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @param  list<float>  $draws
     * @return array<string,mixed>
     */
    public function simulate(string $discipline, array $snapshot, array $plan, array $rules, array $draws): array
    {
        if (in_array($discipline, ['progeny', 'couple', 'breeders'], true) && ($rules['regulation']['format'] ?? '') === $discipline.'_ring') {
            return $this->rings->simulate($discipline, $snapshot, $plan, $rules, $draws);
        }
        if ($discipline === 'agility' && AgilityEntryRules::isCombined($rules['regulation'] ?? [])) {
            return $this->agility->combined($snapshot, $plan, $rules, $draws, $this->simulate(...));
        }
        $this->validateStages($discipline, $snapshot, $plan, $rules, $draws);
        if ($discipline === 'agility') {
            $snapshot['modifiers'] = $this->agility->warmupModifiers($snapshot['gear'] ?? []);
        }
        $preparation = $this->performance->preparation($discipline, $snapshot);
        $simulation = $rules['simulation'] ?? $this->balance['simulation'];
        $exhibition = new ExhibitionSimulation($simulation, $this->regulations);
        $noseworkTimeLimit = $discipline === 'nosework'
            ? $this->nosework->timeLimit($snapshot, $rules, $plan) : null;
        $progeny = $discipline === 'progeny' ? $exhibition->documentaryProgeny($snapshot) : null;
        $run = new RegulatedEventRun($preparation);
        foreach ($rules['stages'] as $index => $key) {
            $fatigue = $run->fatigue();
            $focus = $run->focus();
            $decision = $plan['stages'][$index];
            if (! is_string($key) || ! isset($simulation['tactics'][$decision])) {
                throw new InvalidArgumentException('Unknown stage or decision.');
            }
            $tactic = $simulation['tactics'][$decision];
            $quality = $this->performance->stageQuality($discipline, $snapshot['stats'], $snapshot['skills'] ?? [], min(2, $index), $rules['stage_weights'] ?? null) * $preparation['careMultiplier'];
            $chance = $this->mistakeChance($simulation, $preparation, $index, $quality, $focus, $fatigue, $tactic['risk']);
            $firstError = $draws[$index * 2] < $chance;
            $secondError = $draws[$index * 2 + 1] < $chance * self::SECOND_ERROR_MULTIPLIER;
            $stagePenalties = (int) $firstError + (int) $secondError;
            $duration = max(1.0, ($simulation['base_stage_seconds'] - $quality * $simulation['quality_time_reduction'] + $fatigue * self::FATIGUE_TIME_PENALTY)
                / max(self::MINIMUM_PACE, $tactic['pace'] * (1 + $preparation['modifiers']['pace'])));
            $stageQualified = true;
            $note = $stagePenalties > 0 ? 'precision' : 'clear';
            $showFactors = ['exterior' => null, 'exteriorContribution' => 0.0, 'presentationContribution' => 0.0];
            $extra = [];
            $miss = false;
            if ($noseworkTimeLimit !== null) {
                $search = $this->nosework->stage($plan, $rules, $firstError, $secondError, $duration, $noseworkTimeLimit);
                $stageScore = $search['score'];
                $note = $search['note'];
                $extra = $search['details'];
                $stageQualified = $extra['qualified'];
                $miss = $search['miss'];
            } elseif ($discipline === 'conformation') {
                ['score' => $stageScore, 'factors' => $showFactors] = $exhibition->stage($snapshot, $key, $decision, $preparation, $focus, $stagePenalties);
            } elseif ($progeny !== null) {
                $stageQualified = $progeny['qualified'];
                $stageScore = $progeny['scores'][min(2, $index)];
                $stagePenalties = 0;
                $duration = 0.0;
                $note = 'progeny';
            } else {
                if ($discipline === 'canicross') {
                    $duration += $stagePenalties * ($rules['canicross_fault_seconds'] ?? GameEventPerformance::DEFAULT_CANICROSS_FAULT_SECONDS);
                }
                $stageScore = -$duration;
            }
            $run->record([
                'key' => $key, 'decision' => $decision, 'time' => $duration, 'penalties' => $stagePenalties,
                'conditionTiming' => 'before',
                'score' => $stageScore, 'fatigue' => round($fatigue, 2), 'focus' => round($focus, 2), 'note' => $note,
                'qualified' => $stageQualified,
                'factors' => ['quality' => round($quality, 4), 'careMultiplier' => $preparation['careMultiplier'],
                    'consistencyBonus' => $preparation['consistencyBonus'],
                    'mistakeChance' => round(1 - (1 - $chance) * (1 - $chance * self::SECOND_ERROR_MULTIPLIER), 4),
                    'startFatigue' => round($fatigue, 4), 'startFocus' => round($focus, 4),
                    ...$showFactors],
                ...$extra,
            ], $tactic, $miss, $discipline === 'agility' && $secondError);
        }

        return $run->finish($discipline, $plan, $rules, $exhibition, $this->agility);
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @param  list<float>  $draws
     */
    private function validateStages(string $discipline, array $snapshot, array $plan, array $rules, array $draws): void
    {
        $stageKeys = $rules['stages'] ?? null;
        $decisions = $plan['stages'] ?? null;
        if (($rules['version'] ?? null) !== self::VERSION || ($snapshot['version'] ?? null) !== self::SNAPSHOT_VERSION
            || ! is_array($stageKeys) || ! array_is_list($stageKeys) || count($stageKeys) < 1 || count($stageKeys) > 5
            || ! is_array($decisions) || ! array_is_list($decisions) || count($decisions) !== count($stageKeys)
            || count($draws) < count($stageKeys) * 2 || ! in_array($discipline, ['conformation', 'progeny', 'agility', 'nosework', 'canicross'], true)) {
            throw new InvalidArgumentException('Invalid regulated event simulation.');
        }
        foreach ($draws as $draw) {
            if (! is_finite($draw) || $draw < 0 || $draw > 1) {
                throw new InvalidArgumentException('Event draws must be finite probabilities.');
            }
        }
    }

    /**
     * @param  array<string,mixed>  $simulation
     * @param  Preparation  $preparation
     */
    private function mistakeChance(array $simulation, array $preparation, int $index, float $quality, float $focus, float $fatigue, float $risk): float
    {
        return max($simulation['minimum_error_probability'], min($simulation['maximum_error_probability'],
            $simulation['base_error_probability'] + $simulation['stage_difficulty'][$index]
            - $quality * $simulation['quality_error_reduction'] - $focus * $simulation['focus_error_reduction']
            + $fatigue * $simulation['fatigue_error_increase'] + $risk
            - $preparation['consistencyBonus'] - $preparation['modifiers']['precision']));
    }
}
