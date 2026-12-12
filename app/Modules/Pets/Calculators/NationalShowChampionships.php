<?php

namespace App\Modules\Pets\Calculators;

final readonly class NationalShowChampionships
{
    private const array NATIONAL_YOUTH_TITLE_RULES = ['JCH_RUS' => 3, 'VCH_RUS' => 3];

    public const array RUSSIAN_GRAND_TITLE_COMPONENTS = ['GRAND_CH_RUS' => ['CH_RUS', 'CH_CLUB'], 'JGRAND_CH_RUS' => ['JCH_RUS', 'JCH_CLUB'], 'VGRAND_CH_RUS' => ['VCH_RUS', 'VCH_CLUB']];

    private const int RUSSIAN_STANDARD_CERTIFICATES = 4;

    private const int RUSSIAN_NO_INTERVAL_CERTIFICATES = 6;

    public function __construct(private ChampionshipProgress $criteria, private int $intervalSeconds) {}

    /**
     * @param  array<string,mixed>  $profile
     * @return array<string,non-empty-list<array<string,mixed>>>
     */
    public function proofs(array $profile, NationalShowEvidence $national): array
    {
        $held = $profile['championships'] ?? [];
        $awards = [];
        foreach (self::NATIONAL_YOUTH_TITLE_RULES as $title => $count) {
            $credits = $national->credits($title);
            $this->grant($awards, $held, $title, $credits, $this->criteria->meets($credits, $count, $count));
        }
        $juniorChampion = in_array('JCH_RUS', $held, true) || isset($awards['JCH_RUS']);
        $this->grant($awards, $held, 'CH_RUS', $national->credits('CH_RUS'), $this->qualifiesForAdultTitle($national, $juniorChampion));
        foreach (NationalShowEvidence::RKF_CERTIFICATES as $title => $certificate) {
            $receipts = $national->certificates($certificate);
            $this->grant($awards, $held, $title, $receipts, $receipts !== []);
        }
        foreach (NationalShowEvidence::CLUB_RULES as $title => [$certificate, $count, $monobreed]) {
            $receipts = $national->certificates($certificate);
            $working = NationalShowEvidence::meetsWorkingRequirement($profile, $title === 'CH_CLUB');
            $this->grant($awards, $held, $title, $receipts, $working && $this->criteria->meets($receipts, $count, $count) && $national->specialtyCount($certificate) >= $monobreed);
        }
        $available = [...$held, ...array_keys($awards)];
        foreach (self::RUSSIAN_GRAND_TITLE_COMPONENTS as $title => $required) {
            $this->grant($awards, $held, $title, $national->receipts, count(array_intersect($required, $available)) === count($required));
        }

        return $awards;
    }

    private function qualifiesForAdultTitle(NationalShowEvidence $national, bool $juniorChampion): bool
    {
        $credits = $national->credits('CH_RUS');
        $standard = self::RUSSIAN_STANDARD_CERTIFICATES;
        $withoutInterval = self::RUSSIAN_NO_INTERVAL_CERTIFICATES;
        if (! $this->criteria->meets($credits, $standard, $standard)) {
            return false;
        }

        return $juniorChampion
            || $this->criteria->span($credits) >= $this->intervalSeconds
            || $this->criteria->meets($national->specialCredits(), $standard, $standard)
            || $this->criteria->meets($credits, $withoutInterval, $withoutInterval);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $awards
     * @return list<array<string,mixed>>
     */
    public function progress(array $profile, array $history, array $awards, int $at, int $validAfter): array
    {
        $national = new NationalShowEvidence($history, $validAfter);
        $nationalGates = $this->criteria->profileRequirements($profile, 'rkf');
        $goals = [];
        foreach (self::NATIONAL_YOUTH_TITLE_RULES as $code => $count) {
            $certificate = NationalShowEvidence::CERTIFICATES[$code];
            $receipts = $national->credits($code);
            $sources = $national->sources($code, $receipts);
            $requirements = [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count)];
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $sources, $requirements,
                [$this->criteria->target($receipts, [$certificate], $count)],
                $this->criteria->excluded($history, $sources, [$certificate, 'R_'.$certificate], $validAfter))], $profile, $awards);
        }
        $heldTitles = $profile['championships'] ?? [];
        $availableTitles = [...array_values($heldTitles), ...array_column($awards, 'code')];
        $paths = $this->adultTitlePaths(
            $national,
            $nationalGates,
            in_array('JCH_RUS', $heldTitles, true),
            in_array('JCH_RUS', $availableTitles, true),
            $at,
        );
        $goals[] = $this->criteria->goal('CH_RUS', $paths, $profile, $awards);

        return [
            ...$goals,
            ...$this->clubGoals($national, $profile, $history, $awards, $validAfter),
            ...$this->grandGoals($profile, $history, $awards, $availableTitles),
        ];
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $awards
     * @return list<array<string,mixed>>
     */
    private function clubGoals(NationalShowEvidence $national, array $profile, array $history, array $awards, int $validAfter): array
    {
        $nationalGates = $this->criteria->profileRequirements($profile, 'rkf');
        $goals = [];
        foreach (NationalShowEvidence::RKF_CERTIFICATES as $code => $certificate) {
            $receipts = $national->certificates($certificate);
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts,
                [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], 1)],
                [['codes' => [$certificate]]], $this->criteria->excluded($history, $receipts, [$certificate], $validAfter))], $profile, $awards);
        }
        foreach (NationalShowEvidence::CLUB_RULES as $code => [$certificate, $count, $monobreed]) {
            $receipts = $national->certificates($certificate);
            $specialtyCount = $national->specialtyCount($certificate);
            $working = NationalShowEvidence::meetsWorkingRequirement($profile, $code === 'CH_CLUB');
            $target = $this->criteria->target($receipts, [$certificate], $count);
            if ($specialtyCount < $monobreed) {
                $target['rank'] = 'specialty';
            }
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts,
                [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count),
                    $this->criteria->requirement('specialty_certificates', 'count', $specialtyCount, $monobreed, [$certificate]),
                    $this->criteria->requirement('working_certificate', 'document', (int) $working, 1)],
                [$target],
                $this->criteria->excluded($history, $receipts, [$certificate], $validAfter))], $profile, $awards);
        }

        return $goals;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $awards
     * @param  list<string>  $availableTitles
     * @return list<array<string,mixed>>
     */
    private function grandGoals(array $profile, array $history, array $awards, array $availableTitles): array
    {
        $nationalGates = $this->criteria->profileRequirements($profile, 'rkf');
        $goals = [];
        foreach (self::RUSSIAN_GRAND_TITLE_COMPONENTS as $code => $required) {
            $receipts = array_values(array_filter($history, fn (array $receipt): bool => in_array($receipt['code'], $required, true)));
            $requirements = [...$nationalGates];
            foreach ($required as $component) {
                $requirements[] = $this->criteria->requirement('titles', 'document', (int) in_array($component, $availableTitles, true), 1, [$component]);
            }
            $missing = array_values(array_diff($required, $availableTitles));
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('national_and_breed_championships', $receipts, $requirements, $missing === [] ? [] : [['codes' => $missing]])], $profile, $awards);
        }

        return $goals;
    }

    /**
     * @param  list<array<string,mixed>>  $nationalGates
     * @return list<array<string,mixed>>
     */
    private function adultTitlePaths(
        NationalShowEvidence $national,
        array $nationalGates,
        bool $heldJuniorTitle,
        bool $juniorChampion,
        int $at,
    ): array {
        $receipts = $national->credits('CH_RUS');
        $sources = $national->sources('CH_RUS', $receipts);
        $special = $national->specialCredits();
        $specialSources = $national->sources('CH_RUS', $special);
        $counts = $this->criteria->receiptRequirements($receipts, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES);
        $target = $this->criteria->target($receipts, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES);
        $interval = $this->criteria->interval($receipts, $this->intervalSeconds);
        $juniorProof = [];
        if ($juniorChampion && ! $heldJuniorTitle) {
            $juniorProof = $national->sources('JCH_RUS', $national->credits('JCH_RUS'));
        }
        $juniorTargets = $this->criteria->meets($receipts, self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES) ? [] : [$target];
        if (! $juniorChampion) {
            $juniorTargets[] = ['codes' => ['JCH_RUS']];
        }

        return [
            $this->criteria->path('standard_interval', $sources, [...$nationalGates, ...$counts, $interval],
                [[...$target, 'notBefore' => $interval['ready_at'] ?? $at]]),
            $this->criteria->path('junior_champion', [...$sources, ...$juniorProof], [...$nationalGates, ...$counts,
                $this->criteria->requirement('titles', 'document', (int) $juniorChampion, 1, ['JCH_RUS'])], $juniorTargets),
            $this->criteria->path('special_certificates', $specialSources, [...$nationalGates,
                ...$this->criteria->receiptRequirements($special, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES)],
                array_map(fn (string $rank): array => [...$this->criteria->target($special, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES), 'rank' => $rank], NationalShowEvidence::SPECIAL_RANKS)),
            $this->criteria->path('six_certificates', $sources, [...$nationalGates,
                ...$this->criteria->receiptRequirements($receipts, ['CAC'], self::RUSSIAN_NO_INTERVAL_CERTIFICATES, self::RUSSIAN_NO_INTERVAL_CERTIFICATES)], [$this->criteria->target($receipts, ['CAC'], self::RUSSIAN_NO_INTERVAL_CERTIFICATES)]),
        ];
    }

    /**
     * @param  array<string,non-empty-list<array<string,mixed>>>  $awards
     * @param  list<string>  $held
     * @param  list<array<string,mixed>>  $receipts
     */
    private function grant(array &$awards, array $held, string $code, array $receipts, bool $eligible): void
    {
        if (! $eligible || $receipts === [] || in_array($code, $held, true)) {
            return;
        }
        $awards[$code] = $receipts;
    }
}
