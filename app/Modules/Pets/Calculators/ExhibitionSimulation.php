<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\GameEventProtocol;
use InvalidArgumentException;

/** @phpstan-import-type Preparation from GameEventProtocol */
final class ExhibitionSimulation
{
    private const int POINTS_PER_PENALTY = 5;

    /** @param array<string,mixed> $simulation */
    public function __construct(private array $simulation, private RegulatedEventRules $regulations) {}

    public static function score(float $exterior, float $presentation, int $penalties): float
    {
        return max(0.0, min(100.0, $exterior + $presentation - $penalties * self::POINTS_PER_PENALTY));
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  Preparation  $preparation
     * @return array{score:float,factors:array{exterior:float,exteriorContribution:float,presentationContribution:float,presentationMultiplier:float}}
     */
    public function stage(array $snapshot, string $key, string $decision, array $preparation, float $focus, int $stagePenalties): array
    {
        $simulation = $this->simulation;
        $showPresentation = $snapshot['show_presentation_multipliers'] ?? $simulation['show_presentation'];
        $value = $snapshot['exterior'][$key] ?? 65;
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new InvalidArgumentException('Exterior must be finite.');
        }
        $exterior = max(0.0, min(100.0, (float) $value));
        $exteriorContribution = $exterior * $simulation['exterior_weight'];
        $presentationMultiplier = $showPresentation[$decision] * (1 + ($key === 'movement' ? $preparation['modifiers']['pace'] : 0));
        $presentationContribution = max(0.0, min(100 * $simulation['presentation_weight'],
            ($preparation['states']['cleanliness'] + $preparation['states']['health'] + $focus) / 3
            * $preparation['careMultiplier'] * $simulation['presentation_weight'] * $presentationMultiplier));
        $stageScore = self::score($exteriorContribution, $presentationContribution, $stagePenalties);

        return [
            'score' => $stageScore,
            'factors' => [
                'exterior' => $exterior,
                'exteriorContribution' => round($exteriorContribution, 4),
                'presentationContribution' => round($presentationContribution, 4),
                'presentationMultiplier' => round($presentationMultiplier, 4),
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $plan
     * @return array{grade:string,qualified:bool}
     */
    public function grade(array $plan, float $score): array
    {
        $young = in_array($plan['exhibition_class'] ?? '', ['baby', 'puppy'], true);
        $grade = $young ? 'not_promising' : 'satisfactory';
        $thresholds = $this->simulation[$young ? 'young_show_grades' : 'show_grades'];
        arsort($thresholds, SORT_NUMERIC);
        foreach ($thresholds as $label => $threshold) {
            if ($score >= $threshold) {
                $grade = $label;
                break;
            }
        }
        $qualified = in_array($grade, ['excellent', 'very_good', 'very_promising', 'promising'], true);

        return ['grade' => $grade, 'qualified' => $qualified];
    }

    /**
     * Historical documentary contests use offspring titles, unlike the linked physical ring.
     *
     * @param  array<string,mixed>  $snapshot
     * @return array{qualified:bool,scores:array{float,float,float}}
     */
    public function documentaryProgeny(array $snapshot): array
    {
        $children = $snapshot['offspring'] ?? [];
        $count = count($children);
        $stageQualified = $this->regulations->allowsOffspringCount($count);
        $types = array_map(fn (array $child): float => (float) ($child['exterior']['type'] ?? 65), $children);
        $average = $count > 0 ? array_sum($types) / $count : 0.0;
        $spread = $count > 0 ? array_sum(array_map(fn (float $value): float => abs($value - $average), $types)) / $count : 100.0;
        $titleCount = array_sum(array_map(fn (array $child): int => min(3, count($child['titles'] ?? [])), $children));

        return ['qualified' => $stageQualified, 'scores' => [
            $average, max(0.0, 100 - $spread * 2), $count > 0 ? min(100.0, $titleCount / $count * 25) : 0.0,
        ]];
    }
}
