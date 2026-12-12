<?php

namespace App\Modules\Pets\Calculators;

final readonly class InternationalChampionships
{
    public const string SHOW_SOURCE = 'fci_championships';

    public const string AGILITY_SOURCE = 'fci_agility_champion';

    private const array YOUTH_CERTIFICATES = ['CIB_J' => 'CACIB_J', 'CIB_V' => 'CACIB_V'];

    private const array EXHIBITION_REQUIREMENTS = [4, 3, 3];

    private const array WORKING_REQUIREMENTS = [2, 2, 2];

    private const array YOUTH_REQUIREMENTS = [3, 3, 3];

    private const array AGILITY_REQUIREMENTS = [2, 2, 2];

    public function __construct(private ChampionshipProgress $criteria, private int $intervalSeconds) {}

    public static function isShowTitle(string $code): bool
    {
        return isset(self::YOUTH_CERTIFICATES[$code]) || in_array($code, ['CIB', 'CIE'], true);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $credentials
     * @return array<string,list<array<string,mixed>>>
     */
    public function proofs(string $discipline, array $profile, array $history, array $credentials, int $at): array
    {
        if (! ($profile['registered'] ?? false) || ! ($profile['recognized_fci'] ?? false) || ! ($profile['pedigree_complete'] ?? false)) {
            return [];
        }
        if ($discipline === 'agility') {
            $receipts = $this->credits($history, 'CACIAG', 'CIAG');

            return $this->criteria->meets($receipts, ...self::AGILITY_REQUIREMENTS)
                && $this->criteria->span($receipts) >= $this->intervalSeconds
                && $this->showGrades($credentials, $at) !== [] ? ['CIAG' => $receipts] : [];
        }
        if ($discipline !== 'conformation') {
            return [];
        }

        $proofs = [];
        foreach (self::YOUTH_CERTIFICATES as $code => $certificate) {
            $receipts = $this->credits($history, $certificate);
            if ($this->criteria->meets($receipts, ...self::YOUTH_REQUIREMENTS)) {
                $proofs[$code] = $receipts;
            }
        }
        $receipts = $this->credits($history, 'CACIB', 'CIB');
        if ($this->criteria->span($receipts) < $this->intervalSeconds) {
            return $proofs;
        }
        $working = (bool) ($profile['working_breed'] ?? false);
        if ((! $working || ($profile['working_certificate'] ?? false)) && $this->criteria->meets($receipts, ...$this->showRequirements('CIB', $working))) {
            $proofs['CIB'] = $receipts;
        }
        if ($working && $this->criteria->meets($receipts, ...$this->showRequirements('CIE', $working))) {
            $proofs['CIE'] = $receipts;
        }

        return $proofs;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $credentials
     * @param  list<array<string,mixed>>  $awards
     * @return list<array<string,mixed>>
     */
    public function progress(string $discipline, array $profile, array $history, array $credentials, int $at, array $awards): array
    {
        $gates = $this->criteria->profileRequirements($profile, 'fci');
        if ($discipline === 'agility') {
            $receipts = $this->credits($history, 'CACIAG', 'CIAG');
            $showGrade = array_values(array_filter($this->showGrades($credentials, $at), fn (array $receipt): bool => ($receipt['title_id'] ?? 0) > 0));
            $interval = $this->criteria->interval($receipts, $this->intervalSeconds);
            $targets = [[...$this->criteria->target($receipts, ['CACIAG'], self::AGILITY_REQUIREMENTS[1], self::AGILITY_REQUIREMENTS[2]),
                'notBefore' => $interval['ready_at'] ?? $at]];
            if ($showGrade === []) {
                $targets[] = ['codes' => ['SHOW_GRADE']];
            }

            return [$this->criteria->goal('CIAG', [$this->criteria->path('standard', [...$receipts, ...$showGrade],
                [...$gates, ...$this->criteria->receiptRequirements($receipts, ['CACIAG'], ...self::AGILITY_REQUIREMENTS),
                    $interval, $this->criteria->requirement('show_grade', 'document', (int) ($showGrade !== []), 1, ['SHOW_GRADE'])],
                $targets)], $profile, $awards)];
        }
        if ($discipline !== 'conformation') {
            return [];
        }

        $goals = [];
        foreach (self::YOUTH_CERTIFICATES as $code => $certificate) {
            $receipts = $this->credits($history, $certificate);
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts,
                [...$gates, ...$this->criteria->receiptRequirements($receipts, [$certificate], ...self::YOUTH_REQUIREMENTS)],
                [$this->criteria->target($receipts, [$certificate], self::YOUTH_REQUIREMENTS[1], self::YOUTH_REQUIREMENTS[2])])], $profile, $awards);
        }
        $receipts = $this->credits($history, 'CACIB', 'CIB');
        $working = (bool) ($profile['working_breed'] ?? false);
        $interval = $this->criteria->interval($receipts, $this->intervalSeconds);
        foreach (['CIB', 'CIE'] as $code) {
            $thresholds = $this->showRequirements($code, $working);
            $requirements = [...$gates, ...$this->criteria->receiptRequirements($receipts, ['CACIB'], ...$thresholds), $interval];
            if ($code === 'CIE') {
                $requirements[] = $this->criteria->requirement('working_breed', 'document', (int) $working, 1);
            } elseif ($working) {
                $requirements[] = $this->criteria->requirement('working_certificate', 'document', (int) ($profile['working_certificate'] ?? false), 1);
            }
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts, $requirements,
                [[...$this->criteria->target($receipts, ['CACIB'], $thresholds[1], $thresholds[2]),
                    'notBefore' => $interval['ready_at'] ?? $at]])], $profile, $awards);
        }

        return $goals;
    }

    /** @return array{int,int,int} */
    private function showRequirements(string $code, bool $working): array
    {
        return $working && $code === 'CIB' ? self::WORKING_REQUIREMENTS : self::EXHIBITION_REQUIREMENTS;
    }

    /**
     * @param  list<array<string,mixed>>  $history
     * @return list<array<string,mixed>>
     */
    private function credits(array $history, string $certificate, ?string $champion = null): array
    {
        $receipts = [];
        $reserves = [];
        foreach ($history as $receipt) {
            if (($receipt['code'] ?? '') === $certificate) {
                $receipts[] = $receipt;
            } elseif ($champion !== null && ($receipt['code'] ?? '') === 'R_'.$certificate
                && in_array($champion, $receipt['details']['winner_championships'] ?? [], true)) {
                $reserves[] = $receipt;
            }
        }

        return [...$receipts, ...$reserves];
    }

    /** @param list<array<string,mixed>> $credentials
     * @return list<array<string,mixed>>
     */
    private function showGrades(array $credentials, int $at): array
    {
        return array_values(array_filter($credentials, fn (array $receipt): bool => ($receipt['code'] ?? '') === 'SHOW_GRADE'
            && ($receipt['discipline'] ?? '') === 'conformation' && ($receipt['rank'] ?? '') === 'cacib'
            && ($receipt['awarded_at'] ?? 0) <= $at
            && in_array($receipt['details']['grade'] ?? '', ['good', 'very_good', 'excellent'], true)));
    }
}
