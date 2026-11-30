<?php

namespace App\Modules\Pets\Calculators;

final class NoseworkStandings
{
    /**
     * @param  array<int,array{rank: int|null, result: array<string,mixed>}>  $entries
     * @return array<int,array<string,mixed>>
     */
    public function calculate(array $entries): array
    {
        $qualifiedByCategory = [];
        foreach ($entries as $id => $entry) {
            foreach ($entry['result']['stages'] as $index => $stage) {
                if ($stage['qualified']) {
                    $qualifiedByCategory[$index][$id] = $stage;
                }
            }
        }
        $ranks = array_map($this->rankCategory(...), $qualifiedByCategory);

        $results = [];
        foreach ($entries as $id => $entry) {
            $result = $entry['result'];
            $standings = [[
                'key' => 'overall', 'rank' => $entry['rank'], 'score' => $result['score'], 'time' => $result['time'],
                'penalties' => $result['penalties'], 'qualified' => $result['qualified'],
            ]];
            foreach ($result['stages'] as $index => $stage) {
                $standings[] = [
                    'key' => $stage['key'], 'rank' => $ranks[$index][$id] ?? null,
                    'score' => $stage['score'], 'time' => $stage['time'], 'penalties' => $stage['penalties'], 'qualified' => $stage['qualified'],
                ];
            }
            $results[$id] = [...$result, 'standings' => $standings];
        }

        return $results;
    }

    /**
     * @param  array<int,array<string,mixed>>  $stages
     * @return array<int,int>
     */
    private function rankCategory(array $stages): array
    {
        uasort($stages, $this->compareStages(...));
        $ranks = [];
        $previous = null;
        $position = 0;
        $rank = 0;
        foreach ($stages as $id => $stage) {
            $position++;
            // Numeric equals are adjacent. The old tiebreaks require strict equality of score and finds.
            if ($previous !== null && $previous['score'] == $stage['score']
                && ($previous['score'] !== $stage['score']
                    || ($previous['found'] == $stage['found'] && $previous['found'] !== $stage['found']))) {
                return $this->rankMixedCategory($stages);
            }
            if ($previous === null || $this->compareStages($previous, $stage) !== 0) {
                $rank = $position;
            }
            $ranks[$id] = $rank;
            $previous = $stage;
        }

        return $ranks;
    }

    /**
     * @param  array<string,mixed>  $first
     * @param  array<string,mixed>  $second
     */
    private function compareStages(array $first, array $second): int
    {
        return ($second['score'] <=> $first['score'])
            ?: ($second['found'] <=> $first['found'])
            ?: ($first['time'] <=> $second['time']);
    }

    /**
     * @param  array<int,array<string,mixed>>  $stages
     * @return array<int,int>
     */
    private function rankMixedCategory(array $stages): array
    {
        $ranks = [];
        foreach ($stages as $id => $stage) {
            $rank = 1;
            foreach ($stages as $candidate) {
                if ($candidate['score'] > $stage['score']
                    || ($candidate['score'] === $stage['score'] && $candidate['found'] > $stage['found'])
                    || ($candidate['score'] === $stage['score'] && $candidate['found'] === $stage['found'] && $candidate['time'] < $stage['time'])) {
                    $rank++;
                }
            }
            $ranks[$id] = $rank;
        }

        return $ranks;
    }
}
