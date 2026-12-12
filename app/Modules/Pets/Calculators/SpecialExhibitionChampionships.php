<?php

namespace App\Modules\Pets\Calculators;

/** @phpstan-import-type WinnerExchange from SpecialExhibitionEvidence */
final class SpecialExhibitionChampionships
{
    private const array BREED_TITLE_RULES = ['CH_BREED' => ['KCHP', 4], 'JCH_BREED' => ['JKCHP', 3], 'VCH_BREED' => ['VKCHP', 3]];

    private const array NATIONAL_CERTIFICATES = ['CH_RUS' => 'CAC', 'JCH_RUS' => 'JCAC', 'VCH_RUS' => 'VCAC'];

    /** @param array<string,mixed> $balance */
    public function __construct(private EventChampionshipRules $legacy, private array $balance, private ChampionshipProgress $criteria = new ChampionshipProgress) {}

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function calculate(array $profile, array $credentials, int $at): array
    {
        return $this->awards($profile, new SpecialExhibitionEvidence($this->balance, $credentials, $at, $profile), $at);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @return list<array<string,mixed>>
     */
    private function awards(array $profile, SpecialExhibitionEvidence $evidence, int $at): array
    {
        $history = $evidence->history;
        $awards = [];
        $standardProfile = $evidence->standardProfile;
        $standardHistory = $evidence->standardHistory;
        foreach ($this->legacy->calculate('conformation', $standardProfile, $standardHistory, $at) as $award) {
            if (isset($evidence->grandTitles[$award['code']])) {
                continue;
            }
            $proof = $standardHistory;
            foreach (array_reverse(array_keys($proof)) as $index) {
                $reduced = $proof;
                unset($reduced[$index]);
                if (in_array($award['code'], array_column($this->legacy->calculate('conformation', $standardProfile, array_values($reduced), $at), 'code'), true)) {
                    $proof = $reduced;
                }
            }
            $this->grant($awards, $history, $profile, $award['code'], array_values($proof), 'standard', '');
        }
        if (! ($profile['registered'] ?? false) || ! ($profile['recognized_rkf'] ?? false)) {
            return $awards;
        }
        if (($profile['pedigree_complete'] ?? false) || ($profile['pedigree_exempt'] ?? false)) {
            $this->nationalExchanges($awards, $evidence, $profile);
            foreach ($evidence->grandTitles as $code => $required) {
                $this->grant($awards, $history, $profile, $code, $evidence->championshipProof($required), 'national_and_breed_championships', '');
            }
        }
        $policies = $this->balance['special_exhibitions'] ?? [];
        foreach ($policies['absolute_winners'] ?? [] as $code => $policy) {
            $winners = $evidence->legWinners($code, $policy);
            foreach ($winners as $receipt) {
                if (($receipt['code'] ?? '') !== $policy['codes'][0]
                    || ($receipt['details']['showLeg'] ?? '') !== $policy['legs'][0]) {
                    continue;
                }
                foreach ($winners as $other) {
                    if (($other['code'] ?? '') === $policy['codes'][1]
                        && ($other['details']['showLeg'] ?? '') === $policy['legs'][1]
                        && $receipt['entry_id'] !== $other['entry_id']
                        && $receipt['details']['showYear'] === $other['details']['showYear']
                        && $receipt['details']['showEdition'] === $other['details']['showEdition']) {
                        $this->grant($awards, $history, $profile, $code, [$receipt, $other], 'paired_show_winners', 'edition:'.$receipt['details']['showEdition'],
                            ['showYear' => $receipt['details']['showYear'], 'showEdition' => $receipt['details']['showEdition'], 'specialShow' => $policy['series']]);
                        break;
                    }
                }
            }
        }
        foreach ($policies['grand_championships'] ?? [] as $code => $policy) {
            $receipts = $evidence->grandCertificates($code, $policy['certificate']);
            $proof = $evidence->distinctProof($receipts, $policy['count']);
            if ($proof !== []) {
                $this->grant($awards, $history, $profile, $code, $proof, 'named_show_rkf_certificates', $this->issueScope($proof));
            }
        }
        foreach ($policies['absolute_championships'] ?? [] as $code => $required) {
            $proof = $evidence->championshipProof($required, $code);
            if ($proof !== []) {
                $this->grant($awards, $history, $profile, $code, $proof, 'absolute_show_winners', $this->issueScope($proof));
            }
        }

        return $awards;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function progress(array $profile, array $credentials, int $at): array
    {
        $evidence = new SpecialExhibitionEvidence($this->balance, $credentials, $at, $profile);
        $history = $evidence->history;
        $validAfter = $evidence->validAfter;
        $awards = $this->awards($profile, $evidence, $at);
        $goals = [];
        foreach ($this->legacy->progress('conformation', $evidence->standardProfile, $evidence->standardHistory, $at) as $goal) {
            if (isset($evidence->grandTitles[$goal['code']])
                || (! ($profile['has_nkp'] ?? true) && in_array($goal['code'], ['CH_CLUB', 'JCH_CLUB', 'VCH_CLUB'], true))) {
                continue;
            }
            $goals[$goal['code']] = $this->criteria->goal($goal['code'], $goal['paths'], $profile, $awards);
        }
        $gates = $this->criteria->profileRequirements([...$profile, 'pedigree_complete' => ($profile['pedigree_complete'] ?? false) || ($profile['pedigree_exempt'] ?? false)], 'rkf');
        $doubleCount = $evidence->doubledCertificateCount();
        foreach (self::NATIONAL_CERTIFICATES as $code => $certificate) {
            $receipts = $evidence->certificates($certificate, doubled: true);
            $target = [...$this->criteria->target($receipts, [$certificate], $doubleCount), 'specialShow' => $evidence->doubledShows($certificate)];
            $paths = $goals[$code]['paths'] ?? [];
            $paths[] = $this->criteria->path('two_doubled_certificates', $receipts,
                [...$gates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $doubleCount, $doubleCount)], [$target],
                $this->criteria->excluded($history, $receipts, [$certificate], $validAfter));
            $goals[$code] = $this->criteria->goal($code, $paths, $profile, $awards);
        }
        if ($evidence->nationalWinner['shows'] !== []) {
            $paths = $goals['CH_RUS']['paths'];
            $paths[] = $this->winnerPath($evidence->nationalWinner, $gates);
            $goals['CH_RUS'] = $this->criteria->goal('CH_RUS', $paths, $profile, $awards);
        }

        $hasClub = (bool) ($profile['has_nkp'] ?? true);
        $clubTitle = $evidence->clubWinner['title'];
        $clubCertificate = $evidence->clubWinner['certificate'];
        foreach ($hasClub ? [$clubTitle => [$clubCertificate, 0]] : self::BREED_TITLE_RULES as $code => [$certificate, $count]) {
            $paths = $goals[$code]['paths'] ?? [];
            if (! $hasClub) {
                $receipts = $evidence->certificates($certificate);
                $paths[] = $this->criteria->path('breed_certificates', $receipts,
                    [...$gates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count),
                        $this->workingRequirement($profile, $code === $clubTitle)],
                    [$this->criteria->target($receipts, [$certificate], $count)],
                    $this->criteria->excluded($history, $receipts, [$certificate], $validAfter));
            }
            if ($code === $clubTitle) {
                $paths[] = $this->winnerPath($evidence->clubWinner, [...$gates, $this->workingRequirement($profile, true)]);
            }
            $goals[$code] = $this->criteria->goal($code, $paths, $profile, $awards);
        }
        foreach ($evidence->grandTitles as $code => $required) {
            $receipts = $evidence->championships($required);
            $path = $this->championshipPath('national_and_breed_championships', $receipts, $required, $gates);
            $goals[$code] = $this->criteria->goal($code, [$path], $profile, $awards);
        }

        $specialGates = $this->criteria->profileRequirements($profile, 'rkf', false);
        $policies = $this->balance['special_exhibitions'] ?? [];
        foreach ($policies['absolute_winners'] ?? [] as $code => $policy) {
            $available = $evidence->legWinners($code, $policy);
            $latest = $available === [] ? null : $available[array_key_last($available)];
            $edition = $profile['showEdition'] ?? $latest['details']['showEdition'] ?? null;
            $year = $profile['showYear'] ?? $latest['details']['showYear'] ?? null;
            $receipts = array_values(array_filter($available, fn (array $receipt): bool => ($edition === null || ($receipt['details']['showEdition'] ?? null) === $edition)
                && ($year === null || ($receipt['details']['showYear'] ?? null) === $year)));
            $requirements = [...$specialGates];
            $targets = [];
            foreach ($policy['legs'] as $index => $leg) {
                $legReceipts = array_values(array_filter($receipts, fn (array $receipt): bool => $receipt['code'] === $policy['codes'][$index] && ($receipt['details']['showLeg'] ?? '') === $leg));
                $requirements[] = [...$this->criteria->requirement('certificates', 'count', (int) ($legReceipts !== []), 1, [$policy['codes'][$index]]), 'showLeg' => $leg];
                if ($legReceipts === []) {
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
            $achieved = $scope !== '' && array_filter($history, fn (array $receipt): bool => ($receipt['kind'] ?? '') === 'championship' && $receipt['code'] === $code && ($receipt['scope_key'] ?? '') === $scope) !== [];
            $goals[$code] = $this->criteria->goal($code, [$this->criteria->path('paired_show_winners', $receipts, $requirements, $targets,
                $this->criteria->excluded($history, $receipts, $policy['codes'], $validAfter, $evidence->usedIds($code)))], $profile, $awards, $scope, true, $achieved);
        }
        foreach ($policies['grand_championships'] ?? [] as $code => $policy) {
            $receipts = $evidence->grandCertificates($code, $policy['certificate']);
            $goals[$code] = $this->criteria->goal($code, [$this->criteria->path('named_show_rkf_certificates', $receipts,
                [...$specialGates, ...$this->criteria->receiptRequirements($receipts, [$policy['certificate']], $policy['count'], $policy['count'])],
                [[...$this->criteria->target($receipts, [$policy['certificate']], $policy['count']), 'specialShow' => SpecialExhibitionEvidence::GRAND_SHOWS]],
                $this->criteria->excluded($history, $receipts, [$policy['certificate']], $validAfter, $evidence->usedIds($code)))], $profile, $awards, repeatable: true);
        }
        foreach ($policies['absolute_championships'] ?? [] as $code => $required) {
            $receipts = $evidence->championships($required, $code);
            $excluded = $this->criteria->excluded($history, $receipts, $required, $validAfter, $evidence->usedIds($code));
            $path = $this->championshipPath('absolute_show_winners', $receipts, $required, $specialGates, $excluded);
            $goals[$code] = $this->criteria->goal($code, [$path], $profile, $awards, repeatable: true);
        }

        return array_values($goals);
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
        return $this->criteria->requirement('working_certificate', 'document', (int) (! $adult || ! ($profile['working_breed'] ?? false) || ($profile['working_certificate'] ?? false)), 1);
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
            $targets[] = ['codes' => [$certificate], 'excludeJudges' => $winner === null ? [] : [$winner['judgeId']]];
        }
        $club = $exchange['title'] !== 'CH_RUS';

        return $this->criteria->path($exchange['path'], [...($winner === null ? [] : [$winner]), ...$others],
            [...$gates,
                $this->criteria->requirement($club ? 'titles' : 'certificates', $club ? 'document' : 'count', (int) ($winner !== null), 1, $codes),
                $this->criteria->requirement('certificates', 'count', (int) ($others !== []), 1, [$certificate])],
            $targets);
    }

    /**
     * @param  list<array<string,mixed>>  $awards
     * @param  array<string,mixed>  $profile
     */
    private function nationalExchanges(array &$awards, SpecialExhibitionEvidence $evidence, array $profile): void
    {
        $history = $evidence->history;
        foreach (self::NATIONAL_CERTIFICATES as $code => $certificate) {
            $receipts = $evidence->certificates($certificate, doubled: true);
            $proof = $evidence->distinctProof($receipts, $evidence->doubledCertificateCount());
            $this->grant($awards, $history, $profile, $code, $proof, 'two_doubled_certificates', '');
        }
        $working = ! ($profile['working_breed'] ?? false) || ($profile['working_certificate'] ?? false);
        foreach ([$evidence->nationalWinner, $evidence->clubWinner] as $exchange) {
            if ($exchange['winner'] !== null && $exchange['others'] !== [] && ($exchange['title'] === 'CH_RUS' || $working)) {
                $this->grant($awards, $history, $profile, $exchange['title'], [$exchange['winner'], $exchange['others'][0]], $exchange['path'], '');
            }
        }
        if (! ($profile['has_nkp'] ?? true)) {
            foreach (self::BREED_TITLE_RULES as $code => [$candidate, $count]) {
                $proof = $evidence->distinctProof($evidence->certificates($candidate), $count);
                if ($code !== 'CH_BREED' || $working) {
                    $this->grant($awards, $history, $profile, $code, $proof, 'breed_certificates', '');
                }
            }
        }
    }

    /** @param list<array<string,mixed>> $proof */
    private function issueScope(array $proof): string
    {
        $ids = array_column($proof, 'title_id');
        sort($ids);

        return 'issue:'.substr(hash('sha256', implode(':', $ids)), 0, 32);
    }

    /** @param list<array<string,mixed>> $awards
     * @param  list<array<string,mixed>>  $history
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $proof
     * @param  array<string,mixed>  $details
     */
    private function grant(array &$awards, array $history, array $profile, string $code, array $proof, string $path, string $scope, array $details = []): void
    {
        if ($proof === [] || ($scope === '' && in_array($code, $profile['championships'] ?? [], true))) {
            return;
        }
        foreach ([...$history, ...$awards] as $existing) {
            if (($existing['kind'] ?? '') === 'championship' && $existing['code'] === $code && ($existing['scope_key'] ?? '') === $scope) {
                return;
            }
        }
        usort($proof, fn (array $first, array $second): int => [$first['awarded_at'], $first['title_id']] <=> [$second['awarded_at'], $second['title_id']]);
        $last = $proof[array_key_last($proof)];
        $awards[] = ['entry_id' => $last['entry_id'], 'code' => $code, 'kind' => 'championship', 'scope_key' => $scope,
            'details' => [...$details, 'credential_title_ids' => array_values(array_unique(array_column($proof, 'title_id'))),
                'credential_entry_ids' => array_values(array_unique(array_column($proof, 'entry_id'))), 'exchange_path' => $path, 'proof_purpose' => 'show:'.$code,
                'source_url' => $this->balance['special_exhibitions']['sources']['titles'] ?? null]];
    }
}
