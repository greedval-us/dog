<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\EventTitleCredentialData;

/**
 * @phpstan-import-type Award from EventTitleCredentialData
 * @phpstan-import-type WinnerExchange from SpecialExhibitionEvidence
 */
final readonly class SpecialExhibitionProgress
{
    /**
     * @param  array<string,mixed>  $profile
     * @param  list<Award>  $awards
     */
    public function __construct(
        private ChampionshipProgress $criteria,
        private SpecialExhibitionEvidence $evidence,
        private array $profile,
        private array $awards,
    ) {}

    /**
     * @param  list<array<string,mixed>>  $standardGoals
     * @param  array<string,mixed>  $policies
     * @return list<array<string,mixed>>
     */
    public function goals(array $standardGoals, array $policies): array
    {
        $goals = [];
        foreach ($standardGoals as $goal) {
            if (isset($this->evidence->grandTitles[$goal['code']])
                || (! ($this->profile['has_nkp'] ?? true) && isset(NationalShowEvidence::CLUB_RULES[$goal['code']]))) {
                continue;
            }
            $goals[$goal['code']] = $this->criteria->goal($goal['code'], $goal['paths'], $this->profile, $this->awards);
        }
        $gates = $this->criteria->profileRequirements([...$this->profile, 'pedigree_complete' => ($this->profile['pedigree_complete'] ?? false) || ($this->profile['pedigree_exempt'] ?? false)], 'rkf');
        $this->nationalGoals($goals, $gates);
        $this->breedGoals($goals, $gates);

        return [...array_values($goals), ...$this->specialGoals($policies)];
    }

    /**
     * @param  array<string,array<string,mixed>>  $goals
     * @param  list<array<string,mixed>>  $gates
     */
    private function nationalGoals(array &$goals, array $gates): void
    {
        $doubleCount = $this->evidence->doubledCertificateCount();
        foreach (EventChampionshipRules::NATIONAL_CERTIFICATES as $code => $certificate) {
            $receipts = $this->evidence->certificates($certificate, doubled: true);
            $target = [...$this->criteria->target($receipts, [$certificate], $doubleCount), 'specialShow' => $this->evidence->doubledShows($certificate)];
            $paths = $goals[$code]['paths'] ?? [];
            $paths[] = $this->criteria->path('two_doubled_certificates', $receipts,
                [...$gates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $doubleCount, $doubleCount)], [$target],
                $this->criteria->excluded($this->evidence->history, $receipts, [$certificate], $this->evidence->validAfter));
            $goals[$code] = $this->criteria->goal($code, $paths, $this->profile, $this->awards);
        }
        if ($this->evidence->nationalWinner['shows'] !== []) {
            $paths = $goals['CH_RUS']['paths'];
            $paths[] = $this->winnerPath($this->evidence->nationalWinner, $gates);
            $goals['CH_RUS'] = $this->criteria->goal('CH_RUS', $paths, $this->profile, $this->awards);
        }
    }

    /**
     * @param  array<string,array<string,mixed>>  $goals
     * @param  list<array<string,mixed>>  $gates
     */
    private function breedGoals(array &$goals, array $gates): void
    {
        $hasClub = (bool) ($this->profile['has_nkp'] ?? true);
        $clubTitle = $this->evidence->clubWinner['title'];
        $clubCertificate = $this->evidence->clubWinner['certificate'];
        foreach ($hasClub ? [$clubTitle => [$clubCertificate, 0]] : SpecialExhibitionChampionships::BREED_TITLE_RULES as $code => [$certificate, $count]) {
            $paths = $goals[$code]['paths'] ?? [];
            if (! $hasClub) {
                $receipts = $this->evidence->certificates($certificate);
                $paths[] = $this->criteria->path('breed_certificates', $receipts,
                    [...$gates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count),
                        $this->workingRequirement($this->profile, $code === $clubTitle)],
                    [$this->criteria->target($receipts, [$certificate], $count)],
                    $this->criteria->excluded($this->evidence->history, $receipts, [$certificate], $this->evidence->validAfter));
            }
            if ($code === $clubTitle) {
                $paths[] = $this->winnerPath($this->evidence->clubWinner, [...$gates, $this->workingRequirement($this->profile, true)]);
            }
            $goals[$code] = $this->criteria->goal($code, $paths, $this->profile, $this->awards);
        }
        foreach ($this->evidence->grandTitles as $code => $required) {
            $receipts = $this->evidence->championships($required);
            $path = $this->championshipPath('national_and_breed_championships', $receipts, $required, $gates);
            $goals[$code] = $this->criteria->goal($code, [$path], $this->profile, $this->awards);
        }
    }

    /**
     * @param  array<string,mixed>  $policies
     * @return list<array<string,mixed>>
     */
    private function specialGoals(array $policies): array
    {
        $goals = [];
        $specialGates = $this->criteria->profileRequirements($this->profile, 'rkf', false);
        foreach ($policies['absolute_winners'] ?? [] as $code => $policy) {
            $goals[] = $this->pairedShowGoal($code, $policy, $specialGates);
        }
        foreach ($policies['grand_championships'] ?? [] as $code => $policy) {
            $receipts = $this->evidence->grandCertificates($code, $policy['certificate']);
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('named_show_rkf_certificates', $receipts,
                [...$specialGates, ...$this->criteria->receiptRequirements($receipts, [$policy['certificate']], $policy['count'], $policy['count'])],
                [[...$this->criteria->target($receipts, [$policy['certificate']], $policy['count']), 'specialShow' => SpecialExhibitionEvidence::GRAND_SHOWS]],
                $this->criteria->excluded($this->evidence->history, $receipts, [$policy['certificate']], $this->evidence->validAfter, $this->evidence->usedIds($code)))], $this->profile, $this->awards, repeatable: true);
        }
        foreach ($policies['absolute_championships'] ?? [] as $code => $required) {
            $receipts = $this->evidence->championships($required, $code);
            $excluded = $this->criteria->excluded($this->evidence->history, $receipts, $required, $this->evidence->validAfter, $this->evidence->usedIds($code));
            $path = $this->championshipPath('absolute_show_winners', $receipts, $required, $specialGates, $excluded);
            $goals[] = $this->criteria->goal($code, [$path], $this->profile, $this->awards, repeatable: true);
        }

        return $goals;
    }

    /**
     * @param  array<string,mixed>  $policy
     * @param  list<array<string,mixed>>  $specialGates
     * @return array<string,mixed>
     */
    private function pairedShowGoal(string $code, array $policy, array $specialGates): array
    {
        $winners = $this->evidence->legWinners[$code];
        $edition = $this->profile['showEdition'] ?? $winners->latest['showEdition'] ?? null;
        $year = $this->profile['showYear'] ?? $winners->latest['showYear'] ?? null;
        $receipts = $winners->receipts($edition, $year);
        $requirements = [...$specialGates];
        $targets = [];
        foreach ($policy['legs'] as $index => $leg) {
            $won = $receipts !== [] && $winners->won($edition, $index);
            $requirements[] = [...$this->criteria->requirement('certificates', 'count', (int) $won, 1, [$policy['codes'][$index]]), 'showLeg' => $leg];
            if (! $won) {
                $target = ['codes' => [$policy['codes'][$index]], 'specialShow' => [$policy['series']], 'showLeg' => [$leg]];
                if ($edition !== null && $receipts !== []) {
                    $target['showEdition'] = $edition;
                }
                if ($year !== null && $receipts !== []) {
                    $target['showYear'] = $year;
                }
                $targets[] = $target;
            }
        }
        $scope = $edition === null ? '' : 'edition:'.$edition;
        $achieved = $scope !== '' && array_filter($this->evidence->history, fn (array $receipt): bool => ($receipt['kind'] ?? '') === 'championship' && $receipt['code'] === $code && ($receipt['scope_key'] ?? '') === $scope) !== [];

        return $this->criteria->goal($code, [$this->criteria->path('paired_show_winners', $receipts, $requirements, $targets,
            $this->criteria->excluded($this->evidence->history, $receipts, $policy['codes'], $this->evidence->validAfter, $this->evidence->usedIds($code)))], $this->profile, $this->awards, $scope, true, $achieved);
    }

    /**
     * @param  list<array<string,mixed>>  $receipts
     * @param  list<string>  $required
     * @param  list<array<string,mixed>>  $requirements
     * @param  list<array<string,mixed>>  $excluded
     * @return array<string,mixed>
     */
    private function championshipPath(string $path, array $receipts, array $required, array $requirements, array $excluded = []): array
    {
        $codes = array_column($receipts, 'code');
        foreach ($required as $certificate) {
            $requirements[] = $this->criteria->requirement('titles', 'document', (int) in_array($certificate, $codes, true), 1, [$certificate]);
        }
        $missing = array_values(array_diff($required, $codes));

        return $this->criteria->path($path, $receipts, $requirements, $missing === [] ? [] : [['codes' => $missing]], $excluded);
    }

    /** @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function workingRequirement(array $profile, bool $adult): array
    {
        return $this->criteria->requirement('working_certificate', 'document', (int) NationalShowEvidence::meetsWorkingRequirement($profile, $adult), 1);
    }

    /**
     * @param  WinnerExchange  $exchange
     * @param  list<array<string,mixed>>  $gates
     * @return array<string,mixed>
     */
    private function winnerPath(array $exchange, array $gates): array
    {
        ['winner' => $winner, 'others' => $others, 'certificate' => $certificate, 'shows' => $shows] = $exchange;
        $codes = array_keys($shows);
        $targets = [];
        if ($winner === null) {
            $targets[] = ['codes' => $codes, 'specialShow' => array_values(array_unique($shows))];
        }
        if ($others === []) {
            $targets[] = ['codes' => [$certificate], 'excludeJudges' => isset($winner['judgeId']) ? [$winner['judgeId']] : []];
        }
        $club = $exchange['title'] !== 'CH_RUS';

        return $this->criteria->path($exchange['path'], [...($winner === null ? [] : [$winner]), ...$others],
            [...$gates,
                $this->criteria->requirement($club ? 'titles' : 'certificates', $club ? 'document' : 'count', (int) ($winner !== null), 1, $codes),
                $this->criteria->requirement('certificates', 'count', (int) ($others !== []), 1, [$certificate])],
            $targets);
    }
}
