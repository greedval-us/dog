<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\RegulatedEventCalculation;

/**
 * @phpstan-type FrozenEntry array{id:int,operation_token:string,is_npc:bool,division:string,plan:array<string,mixed>,snapshot:array<string,mixed>}
 * @phpstan-type RankedEntry array{id:int,operation_token:string,is_npc:bool,division:string,plan:array<string,mixed>,snapshot:array<string,mixed>,rank:int|null,result:array<string,mixed>}
 */
class RegulatedEventResults
{
    public function __construct(
        private RegulatedEventSimulator $simulator,
        private GameEventRandomness $randomness,
        private RegulatedExhibitionAwards $shows,
        private RegulatedSportAwards $sports,
        private RegionalSportAwards $regionalSports,
        private SpecialExhibitionAwards $specialShows,
        private ShowGroupRules $groups,
        private NoseworkStandings $nosework,
    ) {}

    /**
     * @param  array<string,mixed>  $rules
     * @param  list<FrozenEntry>  $entries
     */
    public function calculate(string $discipline, array $rules, string $seed, array $entries, bool $groupRing, int $showPlacements): RegulatedEventCalculation
    {
        $protocol = [];
        $divisions = [];
        foreach ($entries as $entry) {
            $result = $this->simulate($discipline, $rules, $seed.':entry:', $entry);
            $protocol[$entry['id']] = [...$entry, 'result' => $this->savedResult($result), 'rank' => null];
            $divisions[$entry['division']][] = $entry['id'];
        }
        $regulation = is_array($rules['regulation'] ?? null) ? $rules['regulation'] : [];
        $odorTest = ($regulation['format'] ?? '') === 'odor_test';
        foreach ($divisions as $ids) {
            if ($discipline === 'agility') {
                $this->runoffs($protocol, $ids, $rules, $seed);
            }
            $this->rank($protocol, $ids, $discipline, $odorTest, $showPlacements);
            if ($discipline === 'nosework' && ! $odorTest) {
                $participants = [];
                foreach ($ids as $id) {
                    $participants[$id] = ['rank' => $protocol[$id]['rank'], 'result' => $protocol[$id]['result']];
                }
                foreach ($this->nosework->calculate($participants) as $id => $result) {
                    $protocol[$id] = [...$protocol[$id], 'result' => $result];
                }
            }
        }

        $expanded = RegulatedEventRules::usesExpandedRegulation($regulation['version'] ?? 1);
        $awards = match (true) {
            $groupRing => $this->rankGroups($protocol, $regulation['format']),
            $discipline === 'conformation' => ($expanded ? $this->specialShows : $this->shows)->calculate($regulation, array_values($protocol)),
            default => ($expanded ? $this->regionalSports : $this->sports)->calculate($discipline, $regulation, array_values($protocol)),
        };
        if ($discipline === 'canicross') {
            $qualified = array_fill_keys(array_column(array_filter($awards, static fn (array $award): bool => $award['code'] === 'RACE_QUALIFICATION'), 'entry_id'), true);
            foreach (array_keys($protocol) as $id) {
                $protocol[$id]['result']['race_qualified'] = isset($qualified[$id]);
            }
        }

        return new RegulatedEventCalculation(array_column($protocol, 'result', 'id'), array_column($protocol, 'rank', 'id'), $awards);
    }

    /**
     * @param  array<string,mixed>  $rules
     * @param  FrozenEntry  $entry
     * @return array<string,mixed>
     */
    private function simulate(string $discipline, array $rules, string $seedPrefix, array $entry): array
    {
        return $this->simulator->simulate($discipline, $entry['snapshot'], $entry['plan'], $rules,
            $this->randomness->draws($seedPrefix.$entry['operation_token'], count($rules['stages']) * 2));
    }

    /**
     * Original array casts round-trip through JSON before ranking, including integral floats.
     *
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>
     */
    private function savedResult(array $result): array
    {
        return json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<int,RankedEntry>  $protocol
     * @param  list<int>  $ids
     * @param  array<string,mixed>  $rules
     */
    private function runoffs(array &$protocol, array $ids, array $rules, string $seed): void
    {
        $ties = [];
        foreach ($ids as $id) {
            $result = $protocol[$id]['result'];
            if (! $result['eliminated']) {
                $ties[$result['total_faults'].':'.$result['time']][] = $id;
            }
        }
        foreach ($ties as $group) {
            if (count($group) < 2) {
                continue;
            }
            foreach ($group as $id) {
                $entry = $protocol[$id];
                $runoff = $this->simulate('agility', $rules, $seed.':runoff:', $entry);
                $entry['result']['runoff'] = $this->savedResult([
                    'total_faults' => $runoff['eliminated'] ? PHP_INT_MAX : $runoff['total_faults'], 'time' => $runoff['time'],
                ]);
                $protocol[$id] = $entry;
            }
        }
    }

    /**
     * @param  array<int,RankedEntry>  $protocol
     * @param  list<int>  $ids
     */
    private function rank(array &$protocol, array $ids, string $discipline, bool $odorTest, int $showPlacements): void
    {
        if ($odorTest) {
            return;
        }
        $compare = function (int $first, int $second) use ($discipline, &$protocol): int {
            return $this->simulator->compareResults($discipline, $protocol[$first]['result'], $protocol[$second]['result']);
        };
        usort($ids, static fn (int $first, int $second): int => $compare($first, $second) ?: ($first <=> $second));
        $previous = null;
        $position = 0;
        foreach ($ids as $id) {
            $entry = $protocol[$id];
            $result = $entry['result'];
            if (! ($result['qualified'] ?? false) || ($result['eliminated'] ?? false)) {
                continue;
            }
            $position++;
            if ($discipline === 'conformation' && $position > $showPlacements) {
                continue;
            }
            $tied = $previous !== null && $compare($previous, $id) === 0 && in_array($discipline, ['nosework', 'agility', 'canicross'], true);
            $entry['rank'] = $tied ? $protocol[$previous]['rank'] : $position;
            $protocol[$id] = $entry;
            $previous = $id;
        }
    }

    /**
     * @param  array<int,RankedEntry>  $protocol
     * @return list<array<string,mixed>>
     */
    private function rankGroups(array &$protocol, string $format): array
    {
        $placements = $this->groups->placements(array_values($protocol), $format);
        $awardsByEntry = [];
        foreach ($placements['awards'] as $award) {
            $awardsByEntry[$award['entry_id']][] = ['code' => $award['code'], 'kind' => $award['kind'], 'details' => $award['details']];
        }
        foreach ($protocol as $id => $entry) {
            $ranking = $placements['rankings'][$id] ?? null;
            $protocol[$id]['rank'] = $ranking['final'] ?? null;
            $protocol[$id]['result']['standings'] = array_map(static fn (string $key): array => [
                'key' => $key, 'rank' => $ranking[$key] ?? null, 'qualified' => $key === 'breed' ? $ranking !== null : ($ranking['breed'] ?? 0) === 1,
                'score' => $entry['result']['score'], 'time' => 0, 'penalties' => $entry['result']['penalties'],
            ], ['breed', 'final']);
            if ($entry['is_npc'] && isset($awardsByEntry[$id])) {
                $protocol[$id]['result'] = $this->savedResult([...$protocol[$id]['result'], 'ring_awards' => $awardsByEntry[$id]]);
            }
        }

        return $placements['awards'];
    }
}
