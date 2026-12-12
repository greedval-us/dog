<?php

namespace App\Modules\Pets\Calculators;

final class EventChampionshipRules
{
    public const array NATIONAL_CERTIFICATES = NationalShowEvidence::CERTIFICATES;

    private const array NATIONAL_YOUTH_TITLE_RULES = ['JCH_RUS' => 3, 'VCH_RUS' => 3];

    private const array RUSSIAN_GRAND_TITLE_COMPONENTS = ['GRAND_CH_RUS' => ['CH_RUS', 'CH_CLUB'], 'JGRAND_CH_RUS' => ['JCH_RUS', 'JCH_CLUB'], 'VGRAND_CH_RUS' => ['VCH_RUS', 'VCH_CLUB']];

    private const int RUSSIAN_STANDARD_CERTIFICATES = 4;

    private const int RUSSIAN_NO_INTERVAL_CERTIFICATES = 6;

    private int $intervalSeconds;

    private LegacySportChampionships $legacySports;

    private InternationalChampionships $international;

    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private ChampionshipProgress $criteria = new ChampionshipProgress)
    {
        $this->intervalSeconds = $balance['regulations']['championship_interval_months'] * PetAgeRules::SECONDS_PER_MONTH;
        $this->legacySports = new LegacySportChampionships($criteria);
        $this->international = new InternationalChampionships($criteria, $this->intervalSeconds);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function calculate(string $discipline, array $profile, array $credentials, int $at): array
    {
        $awards = [];
        foreach ($this->proofs($discipline, $profile, $credentials, $at) as $code => $receipts) {
            $last = $receipts[array_key_last($receipts)];
            $awards[] = ['entry_id' => $last['entry_id'], 'code' => $code, 'kind' => 'championship',
                'details' => ['credential_entry_ids' => array_values(array_unique(array_column($receipts, 'entry_id')))]];
        }

        return $awards;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return array<string,non-empty-list<array<string,mixed>>>
     */
    private function proofs(string $discipline, array $profile, array $credentials, int $at, ?NationalShowEvidence $national = null): array
    {
        $history = array_values(array_filter($credentials, fn (array $credential): bool => ($credential['discipline'] ?? '') === $discipline
            && ($credential['awarded_at'] ?? 0) <= $at));
        usort($history, fn (array $first, array $second): int => $first['awarded_at'] <=> $second['awarded_at']);
        $held = $profile['championships'] ?? [];
        $awards = [];
        $registered = ($profile['registered'] ?? false) && ($profile['recognized_rkf'] ?? false);
        $fullPedigree = $registered && ($profile['pedigree_complete'] ?? false);
        if ($discipline === 'conformation' && $fullPedigree) {
            $national ??= new NationalShowEvidence($history, NationalShowEvidence::validAfter($this->balance, $at));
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
        } elseif ($registered && $discipline !== 'conformation') {
            foreach ($this->legacySports->proofs($discipline, $history) as $title => $proof) {
                $this->grant($awards, $held, $title, $proof, true);
            }
        }
        foreach ($this->international->proofs($discipline, $profile, $history, $credentials, $at) as $title => $proof) {
            $this->grant($awards, $held, $title, $proof, true);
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
     * Keep both halves of a converted reserve pair and every qualifying junior
     * certificate until the adult title's earliest route has been selected.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    public function standardShowProofs(SpecialExhibitionEvidence $evidence, int $at): array
    {
        $profile = $evidence->standardProfile;
        $history = $evidence->standardHistory;
        $national = new NationalShowEvidence($history, $evidence->validAfter);
        $proofs = array_diff_key($this->proofs('conformation', $profile, $history, $at, $national), self::RUSSIAN_GRAND_TITLE_COMPONENTS);
        foreach (array_keys(self::NATIONAL_CERTIFICATES) as $title) {
            if (isset($proofs[$title])) {
                $proofs[$title] = $national->sources($title, $proofs[$title]);
            }
        }
        if (isset($proofs['CH_RUS'], $proofs['JCH_RUS'])) {
            $proofs['CH_RUS'] = [...$proofs['CH_RUS'], ...$proofs['JCH_RUS']];
        }
        foreach ($proofs as $title => $receipts) {
            if (count($receipts) === 1) {
                continue;
            }
            usort($receipts, fn (array $first, array $second): int => [$first['awarded_at'], $first['title_id']] <=> [$second['awarded_at'], $second['title_id']]);
            $proofs[$title] = $this->earliestProof($title, $profile, $receipts, $at);
        }

        return $proofs;
    }

    /**
     * The last receipt of the shortest sufficient prefix is indispensable.
     * Keep it and repeat on the earlier receipts, preserving reverse deletion order.
     *
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $receipts
     * @return list<array<string,mixed>>
     */
    private function earliestProof(string $title, array $profile, array $receipts, int $at): array
    {
        $proof = [];
        $end = count($receipts);
        while ($end > 0) {
            $start = 0;
            while ($start < $end) {
                $middle = intdiv($start + $end, 2);
                $candidate = [...array_slice($receipts, 0, $middle), ...$proof];
                if (isset($this->proofs('conformation', $profile, $candidate, $at)[$title])) {
                    $end = $middle;
                } else {
                    $start = $middle + 1;
                }
            }
            if ($end <= 0) {
                break;
            }
            $end--;
            array_unshift($proof, $receipts[$end]);
        }

        return $proof;
    }

    /**
     * Progress uses the same credit conversion, thresholds and final award verdict as settlement.
     *
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function progress(string $discipline, array $profile, array $credentials, int $at): array
    {
        if (! in_array($discipline, ['conformation', 'agility'], true)) {
            return [];
        }
        $history = array_values(array_filter($credentials, fn (array $receipt): bool => ($receipt['discipline'] ?? '') === $discipline
            && ($receipt['awarded_at'] ?? PHP_INT_MAX) <= $at && ($receipt['title_id'] ?? 0) > 0));
        $awards = $this->calculate($discipline, $profile, $credentials, $at);
        $international = $this->international->progress($discipline, $profile, $history, $credentials, $at, $awards);
        if ($discipline === 'agility') {
            return $international;
        }

        $validAfter = NationalShowEvidence::validAfter($this->balance, $at);
        $national = new NationalShowEvidence($history, $validAfter);
        $nationalGates = $this->criteria->profileRequirements($profile, 'rkf');
        $goals = [];
        foreach (self::NATIONAL_YOUTH_TITLE_RULES as $code => $count) {
            $certificate = self::NATIONAL_CERTIFICATES[$code];
            $receipts = $national->credits($code);
            $sources = $national->sources($code, $receipts);
            $requirements = [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count)];
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $sources, $requirements,
                [$this->criteria->target($receipts, [$certificate], $count)],
                $this->criteria->excluded($history, $sources, [$certificate, 'R_'.$certificate], $validAfter))], $profile, $awards);
        }
        $heldTitles = $profile['championships'] ?? [];
        $availableTitles = [...$heldTitles, ...array_column($awards, 'code')];
        $paths = $this->adultTitlePaths(
            $national,
            $nationalGates,
            in_array('JCH_RUS', $heldTitles, true),
            in_array('JCH_RUS', $availableTitles, true),
            $at,
        );
        $goals[] = $this->criteria->goal('CH_RUS', $paths, $profile, $awards);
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
        foreach (self::RUSSIAN_GRAND_TITLE_COMPONENTS as $code => $required) {
            $receipts = array_values(array_filter($history, fn (array $receipt): bool => in_array($receipt['code'], $required, true)));
            $requirements = [...$nationalGates];
            foreach ($required as $component) {
                $requirements[] = $this->criteria->requirement('titles', 'document', (int) in_array($component, $availableTitles, true), 1, [$component]);
            }
            $missing = array_values(array_diff($required, $availableTitles));
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('national_and_breed_championships', $receipts, $requirements, $missing === [] ? [] : [['codes' => $missing]])], $profile, $awards);
        }

        return [...$goals, ...$international];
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
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return array<string,mixed>
     */
    public function progression(string $discipline, array $profile, array $credentials): array
    {
        return (new SportProgression($this->balance, $this->criteria))->calculate($discipline, $profile, $credentials);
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
