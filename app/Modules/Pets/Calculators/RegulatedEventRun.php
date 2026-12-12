<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\GameEventProtocol;

/** @phpstan-import-type Preparation from GameEventProtocol */
final class RegulatedEventRun
{
    /** @var list<array<string,mixed>> */
    private array $stages = [];

    private float $score = 0.0;

    private float $elapsed = 0.0;

    private int $penalties = 0;

    private int $refusals = 0;

    private int $qualifiedCategories = 0;

    private bool $foundAll = true;

    private float $fatigue;

    private float $focus;

    /** @param Preparation $preparation */
    public function __construct(private readonly array $preparation)
    {
        $this->fatigue = $preparation['initialFatigue'];
        $this->focus = $preparation['initialFocus'];
    }

    public function fatigue(): float
    {
        return $this->fatigue;
    }

    public function focus(): float
    {
        return $this->focus;
    }

    /**
     * Totals use the unrounded values. Only the published stage is rounded.
     *
     * @param  array{score:float,time:float,penalties:int,qualified:bool,...}  $stage
     * @param  array{fatigue:int|float,focus:int|float,...}  $tactic
     */
    public function record(array $stage, array $tactic, bool $miss, bool $refusal): void
    {
        $this->score += $stage['score'];
        $this->elapsed += $stage['time'];
        $this->penalties += $stage['penalties'];
        $this->qualifiedCategories += (int) $stage['qualified'];
        $this->foundAll = $this->foundAll && ! $miss;
        $this->refusals += (int) $refusal;
        $this->fatigue = min(100.0, $this->fatigue + $tactic['fatigue'] * (1 - $this->preparation['modifiers']['stamina']));
        $this->focus = max(0.0, min(100.0, $this->focus + $tactic['focus'] - $stage['penalties'] * 6));
        $stage['time'] = round($stage['time'], 2);
        $stage['score'] = round($stage['score'], 2);
        $this->stages[] = $stage;
    }

    /**
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    public function finish(string $discipline, array $plan, array $rules, ExhibitionSimulation $exhibition, AgilitySimulation $agility): array
    {
        $score = $this->score;
        $faults = (float) $this->penalties;
        $eliminated = false;
        $grade = null;
        $qualified = true;
        if ($discipline === 'conformation') {
            $score /= count($this->stages);
            ['grade' => $grade, 'qualified' => $qualified] = $exhibition->grade($plan, $score);
        } elseif ($discipline === 'agility') {
            ['faults' => $faults, 'grade' => $grade, 'eliminated' => $eliminated] = $agility->finish($this->penalties, $this->refusals, $this->elapsed, $rules);
            $qualified = ! $eliminated;
        } elseif ($discipline === 'nosework' || $discipline === 'progeny') {
            $qualified = $this->qualifiedCategories === count($this->stages);
        }
        $scoresByKey = array_column($this->stages, 'score', 'key');

        return [
            'version' => RegulatedEventSimulator::VERSION, 'score' => round($score, 2), 'time' => round($this->elapsed, 2), 'penalties' => $this->penalties,
            'total_faults' => round($faults, 2), 'eliminated' => $eliminated, 'qualified' => $qualified, 'grade' => $grade,
            'found_all' => $this->foundAll, 'qualified_categories' => $this->qualifiedCategories,
            'search_tiebreak_score' => ($scoresByKey['interior'] ?? 0) + ($scoresByKey[isset($scoresByKey['exterior']) ? 'exterior' : 'objects'] ?? 0),
            'stages' => $this->stages, 'preparation' => $this->preparation,
        ];
    }
}
