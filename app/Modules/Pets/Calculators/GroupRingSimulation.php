<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\GameEventProtocol;
use InvalidArgumentException;

/** @phpstan-import-type Preparation from GameEventProtocol */
final readonly class GroupRingSimulation
{
    /** @param array<string,mixed> $simulation */
    public function __construct(
        private array $simulation,
        private GameEventPerformance $performance,
        private RegulatedEventRules $regulations,
    ) {}

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $rules
     * @param  list<float>  $draws
     * @return array<string,mixed>
     */
    public function simulate(string $discipline, array $snapshot, array $plan, array $rules, array $draws): array
    {
        $members = $snapshot['members'] ?? [];
        $offspring = $snapshot['offspring'] ?? [];
        $format = $discipline.'_ring';
        $validCount = match ($discipline) {
            'progeny' => $this->regulations->allowsOffspringCount(count($offspring)) && count($members) === count($offspring) + 1,
            default => ShowGroupRules::allowsMemberCount($discipline, count($members)),
        };
        if (($rules['version'] ?? null) !== RegulatedEventSimulator::VERSION || ($snapshot['version'] ?? null) !== RegulatedEventSimulator::SNAPSHOT_VERSION
            || ! $validCount
            || ($plan['stages'] ?? []) !== array_fill(0, 3, 'balanced') || count($draws) < 6) {
            throw new InvalidArgumentException('Invalid collective show group.');
        }
        foreach ($draws as $draw) {
            if (! is_finite($draw) || $draw < 0 || $draw > 1) {
                throw new InvalidArgumentException('Event draws must be finite probabilities.');
            }
        }
        $preparation = $this->preparation($members);
        $modifiers = $preparation['modifiers'];
        $states = $preparation['states'];
        $criteria = (new ShowGroupRules)->criteria($discipline === 'progeny' ? $offspring : $members, $format);
        $simulation = $rules['simulation'] ?? $this->simulation;
        $tactic = $simulation['tactics']['balanced'];
        $run = new RegulatedEventRun($preparation);
        $obedience = $preparation['normalizedStats']['obedience'] * $preparation['careMultiplier'];
        foreach ($criteria as $key => $quality) {
            $focus = $run->focus();
            $fatigue = $run->fatigue();
            $mistakes = $run->mistakes($simulation, $draws, $obedience);
            $penalties = $mistakes['penalties'];
            $presentationMultiplier = 1 + ($key === 'movement' ? $modifiers['pace'] : 0);
            $presentation = max(0.0, min(100 * $simulation['presentation_weight'],
                ($states['cleanliness'] + $states['health'] + $focus) / 3 * $preparation['careMultiplier']
                * $simulation['presentation_weight'] * $presentationMultiplier));
            $contribution = $quality * $simulation['exterior_weight'];
            $run->record(['key' => $key, 'decision' => 'balanced', 'time' => 0.0, 'penalties' => $penalties,
                'score' => ExhibitionSimulation::score($contribution, $presentation, $penalties),
                'fatigue' => round($fatigue, 2), 'focus' => round($focus, 2), 'conditionTiming' => 'before',
                'qualified' => true, 'note' => $penalties > 0 ? 'precision' : $format,
                'factors' => ['quality' => round($quality, 4), 'careMultiplier' => $preparation['careMultiplier'],
                    'consistencyBonus' => $preparation['consistencyBonus'], 'mistakeChance' => $mistakes['probability'],
                    'startFatigue' => round($fatigue, 4), 'startFocus' => round($focus, 4), 'exterior' => $quality,
                    'exteriorContribution' => round($contribution, 4), 'presentationContribution' => round($presentation, 4),
                    'presentationMultiplier' => round($presentationMultiplier, 4)]], $tactic, miss: false, refusal: false);
        }
        $stages = $run->stages();

        return ['version' => RegulatedEventSimulator::VERSION, 'format' => $format, 'score' => round(array_sum(array_column($stages, 'score')) / count($stages), 2),
            'time' => 0.0, 'penalties' => array_sum(array_column($stages, 'penalties')), 'eliminated' => false, 'qualified' => true,
            'grade' => $format, 'stages' => $stages, 'preparation' => $preparation,
            'members' => array_map(static fn (array $member): array => ['id' => $member['id'], 'name' => $member['name'],
                'grade' => $member['grade'], 'exhibitionClass' => $member['exhibition_class'],
                ...($discipline !== 'progeny' && isset($member['age_months']) ? ['ageMonths' => $member['age_months']] : [])], $members)];
    }

    /**
     * @param  list<array<string,mixed>>  $members
     * @return Preparation
     */
    private function preparation(array $members): array
    {
        $preparations = array_map(fn (array $member): array => $this->performance->preparation('conformation', $member), $members);
        $average = static fn (string $key): float => array_sum(array_column($preparations, $key)) / count($preparations);
        $modifiers = [];
        foreach (['precision', 'stamina', 'pace', 'focus'] as $metric) {
            $modifiers[$metric] = array_sum(array_column(array_column($preparations, 'modifiers'), $metric)) / count($preparations);
        }
        $states = [];
        $stats = [];
        foreach (array_keys($preparations[0]['states']) as $state) {
            $states[$state] = array_sum(array_column(array_column($preparations, 'states'), $state)) / count($preparations);
        }
        foreach (array_keys($preparations[0]['normalizedStats']) as $stat) {
            $stats[$stat] = array_sum(array_column(array_column($preparations, 'normalizedStats'), $stat)) / count($preparations);
        }

        return ['careMultiplier' => $average('careMultiplier'), 'initialFatigue' => $average('initialFatigue'),
            'initialFocus' => $average('initialFocus'), 'careerExperience' => $average('careerExperience'),
            'consistencyBonus' => $average('consistencyBonus'), 'states' => $states, 'normalizedStats' => $stats, 'modifiers' => $modifiers];
    }
}
