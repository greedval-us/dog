<?php

namespace App\Modules\Pets\Queries;

use App\Modules\Pets\Calculators\RegionalSportChampionships;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\TitleRecommendationTargets;
use App\Modules\Pets\DTO\TitleRecommendationData;

/**
 * @phpstan-type CandidateIndex array<array-key,array<array-key,array<int,array<string,mixed>>>>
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
        $recommendations = new TitleRecommendationTargets($goals);

        foreach ($goals as &$goal) {
            foreach ($goal['paths'] as &$path) {
                $path['events'] = [];
                $path['notes'] ??= [];
                if ($path['ready'] || (($goal['achieved'] ?? false) && ! $goal['repeatable'])) {
                    continue;
                }
                $targets = $recommendations->expand($goal['discipline'], $path['targets']);
                $path['events'] = $this->matching($targets, $byCode, $goal['code'], $goal['discipline'], $locale,
                    $this->needsCompatibleSet($path) && $goal['discipline'] !== 'conformation'
                        ? fn (array $candidate, string $code): bool => $this->completesCompatibleSet($candidate, $code, $goal, $path, $profile, $credentials)
                        : null);
                $qualifying = $path['events'] === [] ? $recommendations->qualifications($goal['discipline'], $targets, $profile) : [];
                if ($qualifying !== []) {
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
                $code = $this->matchingAward($candidate, $target, $goalCode, $discipline, $accept);
                if ($code === null) {
                    continue;
                }
                $matches[$key] = TitleRecommendationData::fromCandidate($candidate, $code, $target['via'] ?? null, $locale);
                if (count($matches) === self::RECOMMENDATIONS_PER_PATH) {
                    return array_values($matches);
                }
                break;
            }
        }

        return array_values($matches);
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @param  array<string,mixed>  $target
     * @param  (callable(array<string,mixed>,string):bool)|null  $accept
     */
    private function matchingAward(array $candidate, array $target, string $goalCode, string $discipline, ?callable $accept): ?string
    {
        if (! $this->matchesContext($target, $candidate)) {
            return null;
        }
        $eventDiscipline = $candidate['event']->discipline;
        $regulation = $candidate['regulation'];
        foreach ($target['codes'] as $code) {
            if (! isset($candidate['codes'][$code])) {
                continue;
            }
            $internationalGrade = $goalCode === 'CIAG' && $code === 'SHOW_GRADE';
            if ($eventDiscipline !== $discipline && ! ($internationalGrade && $eventDiscipline === 'conformation')) {
                continue;
            }
            if ($internationalGrade && ($regulation['rank'] ?? '') !== 'cacib') {
                continue;
            }
            if (str_starts_with($code, 'REG_') && ! RegulatedEventRules::usesExpandedRegulation($regulation['version'] ?? 1)) {
                continue;
            }
            if ($accept !== null && ! $accept($candidate, $code)) {
                continue;
            }
            if (($target['prerequisite'] ?? false) && ! $this->usefulQualification($code, $candidate, $target)) {
                continue;
            }

            return $code;
        }

        return null;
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
}
