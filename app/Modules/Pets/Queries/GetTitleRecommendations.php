<?php

namespace App\Modules\Pets\Queries;

use App\Modules\Pets\Calculators\RegionalSportChampionships;
use App\Modules\Pets\DTO\EventRegulationData;

/**
 * @phpstan-type CandidateIndex array<array-key,array<array-key,array<int,array<string,mixed>>>>
 * @phpstan-type Dependencies array<string,list<list<array<string,mixed>>>>
 */
final class GetTitleRecommendations
{
    private const int RECOMMENDATIONS_PER_PATH = 3;

    public function __construct(private RegionalSportChampionships $championships) {}

    /**
     * @param  list<array<string,mixed>>  $goals
     * @param  list<array<string,mixed>>  $candidates
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function attach(array $goals, array $candidates, array $profile, string $locale, array $credentials = []): array
    {
        usort($candidates, static fn (array $first, array $second): int => [! $first['registered'], ! $first['eligible'], $first['event']->starts_at, $first['event']->id]
            <=> [! $second['registered'], ! $second['eligible'], $second['event']->starts_at, $second['event']->id]);

        $byCode = [];
        foreach ($candidates as $position => $candidate) {
            foreach (array_keys($candidate['codes']) as $code) {
                $byCode[$candidate['event']->discipline][$code][$position] = $candidate;
            }
        }
        $dependencies = [];
        foreach ($goals as $goal) {
            foreach ($goal['paths'] as $path) {
                $dependencies[$goal['discipline']][$goal['code']][] = $path['targets'];
            }
        }

        foreach ($goals as &$goal) {
            foreach ($goal['paths'] as &$path) {
                $path['events'] = [];
                $path['notes'] ??= [];
                if ($path['ready'] || (($goal['achieved'] ?? false) && ! $goal['repeatable'])) {
                    continue;
                }
                $targets = $this->expandTargets($path['targets'], $dependencies[$goal['discipline']]);
                $path['events'] = $this->matching($targets, $byCode, $goal['code'], $goal['discipline'], $locale,
                    $this->needsCompatibleSet($path) && $goal['discipline'] !== 'conformation'
                        ? fn (array $candidate, string $code): bool => $this->completesCompatibleSet($candidate, $code, $goal, $path, $profile, $credentials)
                        : null);
                if ($path['events'] === [] && in_array($goal['discipline'], ['agility', 'nosework'], true)
                    && array_intersect(array_merge(...array_column($targets ?: [['codes' => []]], 'codes')),
                        ['CACAg', 'CACAg_BREED', 'REG_CACAg', 'CACIAG', 'CACNW', 'CACNW_BREED', 'REG_CACNW', 'SPORT_CH_RUS', 'SPORT_CUP_RUS', 'SPORT_CH_RKF', 'SPORT_BREED_RKF']) !== []) {
                    $qualifying = $this->qualificationTargets($goal['discipline'], $profile);
                    $path['events'] = $this->matching($qualifying, $byCode, $goal['code'], $goal['discipline'], $locale);
                    if ($path['events'] !== []) {
                        $path['notes'][] = __('title_progress.notes.prerequisite', [], $locale);
                    }
                }
                if ($path['events'] === []) {
                    $path['notes'][] = __('title_progress.notes.no_events', [], $locale);
                } else {
                    $path['notes'][] = __('title_progress.notes.conditional', [], $locale);
                    $path['notes'][] = __('title_progress.reasons.registration_check', [], $locale);
                }
            }
            unset($path);
        }
        unset($goal);

        return $goals;
    }

    /**
     * @param  list<array<string,mixed>>  $targets
     * @param  Dependencies  $dependencies
     * @param  list<string>  $visited
     * @return list<array<string,mixed>>
     */
    private function expandTargets(array $targets, array $dependencies, array $visited = []): array
    {
        $expanded = $targets;
        foreach ($targets as $target) {
            foreach ($target['codes'] as $code) {
                if (in_array($code, $visited, true)) {
                    continue;
                }
                foreach ($dependencies[$code] ?? [] as $dependency) {
                    foreach ($this->expandTargets($dependency, $dependencies, [...$visited, $code]) as $leaf) {
                        $expanded[] = [...$leaf, ...array_diff_key($target, array_flip(['codes', 'via'])),
                            'excludeRegions' => array_values(array_unique([...($target['excludeRegions'] ?? []), ...($leaf['excludeRegions'] ?? [])])),
                            'excludeJudges' => array_values(array_unique([...($target['excludeJudges'] ?? []), ...($leaf['excludeJudges'] ?? [])])),
                            'via' => $code];
                    }
                }
            }
        }

        return $expanded;
    }

    /**
     * @param  list<array<string,mixed>>  $targets
     * @param  CandidateIndex  $byCode
     * @param  (callable(array<string,mixed>,string):bool)|null  $accept
     * @return list<array<string,mixed>>
     */
    private function matching(array $targets, array $byCode, string $goalCode, string $discipline, string $locale, ?callable $accept = null): array
    {
        $candidates = [];
        foreach ($targets as $target) {
            foreach ($target['codes'] as $code) {
                $candidates += $byCode[$discipline][$code] ?? [];
                if ($goalCode === 'CIAG' && $code === 'SHOW_GRADE') {
                    $candidates += $byCode['conformation'][$code] ?? [];
                }
            }
        }
        ksort($candidates, SORT_NUMERIC);
        $matches = [];
        foreach ($candidates as $candidate) {
            $event = $candidate['event'];
            $key = $event->id.':'.$candidate['classLabel'];
            if (isset($matches[$key])) {
                continue;
            }
            foreach ($targets as $target) {
                if (! $this->matchesContext($target, $candidate)) {
                    continue;
                }
                foreach ($target['codes'] as $code) {
                    if ($event->discipline !== $discipline && ! ($goalCode === 'CIAG' && $code === 'SHOW_GRADE' && $event->discipline === 'conformation')) {
                        continue;
                    }
                    if (! isset($candidate['codes'][$code]) || ($goalCode === 'CIAG' && $code === 'SHOW_GRADE' && ($candidate['regulation']['rank'] ?? '') !== 'cacib')) {
                        continue;
                    }
                    if ((str_starts_with($code, 'REG_') && (int) ($candidate['regulation']['version'] ?? 1) < 2)
                        || ($accept !== null && ! $accept($candidate, $code))) {
                        continue;
                    }
                    if (($target['prerequisite'] ?? false) && ! $this->usefulQualification($code, $candidate, $target)) {
                        continue;
                    }
                    $metadata = EventRegulationData::fromEvent($event, $locale);
                    $name = implode(' · ', array_filter([
                        $metadata['specialShowLabel'] ?? __('events.disciplines.'.$event->discipline, [], $locale),
                        $metadata['showLegLabel'] ?? $metadata['rankLabel'] ?? null,
                    ]));
                    $result = $this->contribution($code, $candidate['codes'][$code], $locale);
                    if (isset($target['via'])) {
                        $result = __('title_progress.contribution.via', ['title' => $this->awardName($target['via'], $locale), 'result' => $result], $locale);
                    }
                    $matches[$key] = [
                        'id' => $event->id, 'name' => $name, 'startsAt' => $event->starts_at->toIso8601String(),
                        'closesAt' => $event->closes_at->toIso8601String(), 'classLabel' => $candidate['classLabel'],
                        'contribution' => $result, 'eligible' => $candidate['eligible'], 'reason' => $candidate['reason'],
                        'registered' => $candidate['registered'],
                        'petId' => $candidate['petId'], 'optionKey' => $candidate['optionKey'],
                    ];
                    if (count($matches) === self::RECOMMENDATIONS_PER_PATH) {
                        return array_values($matches);
                    }
                    break 2;
                }
            }
        }

        return array_values($matches);
    }

    /**
     * @param  array<string,mixed>  $target
     * @param  array<string,mixed>  $candidate
     */
    private function matchesContext(array $target, array $candidate): bool
    {
        $regulation = $candidate['regulation'];
        foreach (['region', 'country', 'showYear', 'showEdition', 'rank'] as $key) {
            if (isset($target[$key]) && ($regulation[$key] ?? null) !== $target[$key]) {
                return false;
            }
        }
        foreach (['specialShow', 'showLeg'] as $key) {
            if (isset($target[$key]) && ! in_array($regulation[$key] ?? '', $target[$key], true)) {
                return false;
            }
        }
        foreach (['excludeRegions' => 'region', 'excludeCountries' => 'country', 'excludeJudges' => 'judgeId'] as $targetKey => $key) {
            if (in_array($regulation[$key] ?? '', $target[$targetKey] ?? [], true)) {
                return false;
            }
        }

        return ! isset($target['notBefore']) || $candidate['event']->ends_at->getTimestamp() >= $target['notBefore'];
    }

    /**
     * @param  array<string,mixed>  $profile
     * @return list<array<string,mixed>>
     */
    private function qualificationTargets(string $discipline, array $profile): array
    {
        if ($discipline === 'agility' && ! in_array(3, $profile['agility_available_levels'] ?? [1], true)) {
            return [['codes' => ['AGILITY_QUALIFICATION'], 'prerequisite' => true, 'profile' => $profile]];
        }
        if ($discipline === 'nosework' && max($profile['nosework_levels'] ?? [0]) < 3) {
            return [['codes' => ['NW_ODOR_TEST', 'NW_CLASS_QUALIFICATION'], 'prerequisite' => true, 'profile' => $profile]];
        }

        return [];
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @param  array<string,mixed>  $target
     */
    private function usefulQualification(string $code, array $candidate, array $target): bool
    {
        $program = $candidate['plan']['program'] ?? '';
        $odor = $candidate['plan']['test_type'] ?? '';

        return match ($code) {
            'NW_ODOR_TEST' => ! in_array($odor, $target['profile']['nosework_tests'][$program] ?? [], true),
            'NW_CLASS_QUALIFICATION' => in_array($candidate['plan']['sport_class'] ?? '', ['nw_0', 'nw_1', 'nw_2'], true)
                && ($target['profile']['nosework_levels'][$program] ?? 0) < 3,
            default => true,
        };
    }

    /** @param array<string,mixed> $path */
    private function needsCompatibleSet(array $path): bool
    {
        $missing = array_values(array_filter($path['requirements'], fn (array $requirement): bool => ! $requirement['met']));

        return count($missing) === 1 && $missing[0]['key'] === 'compatible_evidence';
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @param  array<string,mixed>  $goal
     * @param  array<string,mixed>  $path
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     */
    private function completesCompatibleSet(array $candidate, string $code, array $goal, array $path, array $profile, array $credentials): bool
    {
        $regulation = $candidate['regulation'];
        $proposed = [
            'title_id' => max([0, ...array_column($credentials, 'title_id')]) + 1,
            'entry_id' => max([0, ...array_column($credentials, 'entry_id')]) + 1,
            'code' => $code, 'kind' => str_starts_with($code, 'SPORT_') ? 'championship' : 'certificate',
            'scope_key' => '', 'discipline' => $goal['discipline'], 'regulation_version' => (string) ($regulation['version'] ?? 1),
            'awarded_at' => $candidate['event']->ends_at->getTimestamp(),
            'judgeId' => $regulation['judgeId'] ?? '', 'region' => $regulation['region'] ?? '',
            'country' => $regulation['country'] ?? '', 'rank' => $regulation['rank'] ?? '', 'details' => $regulation,
        ];
        foreach ($this->championships->progress($goal['discipline'], $profile, [...$credentials, $proposed], $proposed['awarded_at']) as $nextGoal) {
            if ($nextGoal['code'] === $goal['code'] && $nextGoal['scope_key'] === $goal['scope_key']) {
                foreach ($nextGoal['paths'] as $nextPath) {
                    if ($nextPath['key'] === $path['key'] && $nextPath['ready']) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @param array{rank:int,minimumParticipants:int} $opportunity */
    private function contribution(string $code, array $opportunity, string $locale): string
    {
        $key = match (true) {
            $code === 'SHOW_GRADE' => 'show_grade',
            str_ends_with($code, '_BREED') => 'breed_winner',
            in_array($code, ['AGILITY_QUALIFICATION', 'NW_ODOR_TEST', 'NW_CLASS_QUALIFICATION'], true) => 'qualify',
            in_array($code, ['EAW', 'EAJW', 'EAVW', 'RW', 'RJW', 'RVW', 'MW', 'MJW', 'MVW', 'CIS_W', 'CIS_JW', 'CIS_VW'], true)
                || preg_match('/^[JV]?(?:CH_RKF_CERT|CLUB_WINNER|BREED_WINNER)$/', $code) === 1 => 'comparison',
            default => 'result',
        };
        $text = __('title_progress.contribution.'.$key, ['certificate' => $this->awardName($code, $locale), 'rank' => $opportunity['rank']], $locale);
        if ($opportunity['minimumParticipants'] > 0) {
            $text .= ' '.__('title_progress.contribution.minimum', ['count' => $opportunity['minimumParticipants']], $locale);
        }

        return $text;
    }

    private function awardName(string $code, string $locale): string
    {
        $key = 'events.regulated_awards.'.$code;
        $name = __($key, [], $locale);

        return $name === $key ? $code : $name;
    }
}
