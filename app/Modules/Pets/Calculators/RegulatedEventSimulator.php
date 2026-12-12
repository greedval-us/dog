<?php

namespace App\Modules\Pets\Calculators;

use InvalidArgumentException;

final class RegulatedEventSimulator
{
    public const VERSION = 3;

    public const SNAPSHOT_VERSION = 1;

    private AgilitySimulation $agility;

    private NoseworkSimulation $nosework;

    private ExhibitionSimulation $exhibition;

    private GroupRingSimulation $rings;

    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private GameEventPerformance $performance = new GameEventPerformance)
    {
        $regulations = new RegulatedEventRules($balance);
        $this->agility = new AgilitySimulation($balance['regulations']['agility'], $performance);
        $this->nosework = new NoseworkSimulation($balance['regulations']['nosework'], $regulations);
        $this->exhibition = new ExhibitionSimulation($balance['simulation'], $regulations);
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
        if ($discipline === 'agility' && ($rules['regulation']['version'] ?? 1) >= 2 && ($rules['regulation']['format'] ?? '') === 'agility_combined') {
            return $this->agility->combined($snapshot, $plan, $rules, $draws, $this->simulate(...));
        }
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
        if ($discipline === 'agility') {
            $snapshot['modifiers'] = $this->agility->warmupModifiers($snapshot['gear'] ?? []);
        }
        $preparation = $this->performance->preparation($discipline, $snapshot);
        $simulation = $this->balance['simulation'];
        $noseworkTimeLimit = $discipline === 'nosework'
            ? $this->nosework->timeLimit($snapshot, $rules, $plan) : null;
        $progeny = $discipline === 'progeny' ? $this->exhibition->documentaryProgeny($snapshot) : null;
        $fatigue = $preparation['initialFatigue'];
        $focus = $preparation['initialFocus'];
        $stages = [];
        $score = 0.0;
        $elapsed = 0.0;
        $penalties = 0;
        $refusals = 0;
        $qualifiedCategories = 0;
        $foundAll = true;
        foreach ($stageKeys as $index => $key) {
            $decision = $decisions[$index];
            if (! is_string($key) || ! isset($simulation['tactics'][$decision])) {
                throw new InvalidArgumentException('Unknown stage or decision.');
            }
            $tactic = $simulation['tactics'][$decision];
            $quality = $this->performance->stageQuality($discipline, $snapshot['stats'], $snapshot['skills'] ?? [], min(2, $index), $rules['stage_weights'] ?? null) * $preparation['careMultiplier'];
            $chance = max($simulation['minimum_error_probability'], min($simulation['maximum_error_probability'],
                $simulation['base_error_probability'] + $simulation['stage_difficulty'][$index]
                - $quality * $simulation['quality_error_reduction'] - $focus * $simulation['focus_error_reduction']
                + $fatigue * $simulation['fatigue_error_increase'] + $tactic['risk']
                - $preparation['consistencyBonus'] - $preparation['modifiers']['precision']));
            $firstError = $draws[$index * 2] < $chance;
            $secondError = $draws[$index * 2 + 1] < $chance * 0.4;
            $stagePenalties = (int) $firstError + (int) $secondError;
            $duration = max(1.0, ($simulation['base_stage_seconds'] - $quality * $simulation['quality_time_reduction'] + $fatigue * 0.4)
                / max(0.4, $tactic['pace'] * (1 + $preparation['modifiers']['pace'])));
            $stageQualified = true;
            $note = $stagePenalties > 0 ? 'precision' : 'clear';
            $showFactors = ['exterior' => null, 'exteriorContribution' => 0.0, 'presentationContribution' => 0.0];
            $extra = [];
            if ($noseworkTimeLimit !== null) {
                $search = $this->nosework->stage($plan, $rules, $firstError, $secondError, $duration, $noseworkTimeLimit);
                $stageScore = $search['score'];
                $note = $search['note'];
                $extra = $search['details'];
                $stageQualified = $extra['qualified'];
                $foundAll = $foundAll && ! $search['miss'];
            } elseif ($discipline === 'conformation') {
                ['score' => $stageScore, 'factors' => $showFactors] = $this->exhibition->stage($snapshot, $key, $decision, $preparation, $focus, $stagePenalties);
            } elseif ($progeny !== null) {
                $stageQualified = $progeny['qualified'];
                $stageScore = $progeny['scores'][min(2, $index)];
                $stagePenalties = 0;
                $duration = 0.0;
                $note = 'progeny';
            } elseif ($discipline === 'agility') {
                $refusals += (int) $secondError;
                $stageScore = -$duration;
            } else {
                $duration += $stagePenalties * ($rules['canicross_fault_seconds'] ?? GameEventPerformance::DEFAULT_CANICROSS_FAULT_SECONDS);
                $stageScore = -$duration;
            }
            $stages[] = [
                'key' => $key, 'decision' => $decision, 'time' => round($duration, 2), 'penalties' => $stagePenalties,
                'conditionTiming' => 'before',
                'score' => round($stageScore, 2), 'fatigue' => round($fatigue, 2), 'focus' => round($focus, 2), 'note' => $note,
                'qualified' => $stageQualified,
                'factors' => ['quality' => round($quality, 4), 'careMultiplier' => $preparation['careMultiplier'],
                    'consistencyBonus' => $preparation['consistencyBonus'],
                    'mistakeChance' => round(1 - (1 - $chance) * (1 - $chance * 0.4), 4),
                    'startFatigue' => round($fatigue, 4), 'startFocus' => round($focus, 4),
                    ...$showFactors],
                ...$extra,
            ];
            $score += $stageScore;
            $elapsed += $duration;
            $penalties += $stagePenalties;
            $qualifiedCategories += (int) $stageQualified;
            $fatigue = min(100.0, $fatigue + $tactic['fatigue'] * (1 - $preparation['modifiers']['stamina']));
            $focus = max(0.0, min(100.0, $focus + $tactic['focus'] - $stagePenalties * 6));
        }
        $faults = (float) $penalties;
        $eliminated = false;
        $grade = null;
        $qualified = true;
        if ($discipline === 'conformation') {
            $score /= count($stages);
            ['grade' => $grade, 'qualified' => $qualified] = $this->exhibition->grade($plan, $score);
        } elseif ($discipline === 'agility') {
            ['faults' => $faults, 'grade' => $grade, 'eliminated' => $eliminated] = $this->agility->finish($penalties, $refusals, $elapsed, $rules);
            $qualified = ! $eliminated;
        } elseif ($discipline === 'nosework' || $discipline === 'progeny') {
            $qualified = $qualifiedCategories === count($stages);
        }
        $scoresByKey = array_column($stages, 'score', 'key');

        return [
            'version' => self::VERSION, 'score' => round($score, 2), 'time' => round($elapsed, 2), 'penalties' => $penalties,
            'total_faults' => round($faults, 2), 'eliminated' => $eliminated, 'qualified' => $qualified, 'grade' => $grade,
            'found_all' => $foundAll, 'qualified_categories' => $qualifiedCategories,
            'search_tiebreak_score' => ($scoresByKey['interior'] ?? 0) + ($scoresByKey[isset($scoresByKey['exterior']) ? 'exterior' : 'objects'] ?? 0),
            'stages' => $stages, 'preparation' => $preparation,
        ];
    }
}
