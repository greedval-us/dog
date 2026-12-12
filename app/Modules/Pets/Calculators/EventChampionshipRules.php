<?php

namespace App\Modules\Pets\Calculators;

final class EventChampionshipRules
{
    public const array NATIONAL_CERTIFICATES = ['CH_RUS' => 'CAC', 'JCH_RUS' => 'JCAC', 'VCH_RUS' => 'VCAC'];

    private const array NATIONAL_YOUTH_TITLE_RULES = ['JCH_RUS' => 3, 'VCH_RUS' => 3];

    private const array RKF_TITLE_CERTIFICATES = ['CH_RKF' => 'CH_RKF_CERT', 'JCH_RKF' => 'JCH_RKF_CERT', 'VCH_RKF' => 'VCH_RKF_CERT'];

    private const array CLUB_TITLE_RULES = ['CH_CLUB' => ['KCHK', 4, 2], 'JCH_CLUB' => ['JKCHK', 3, 1], 'VCH_CLUB' => ['VKCHK', 3, 1]];

    private const array RUSSIAN_GRAND_TITLE_COMPONENTS = ['GRAND_CH_RUS' => ['CH_RUS', 'CH_CLUB'], 'JGRAND_CH_RUS' => ['JCH_RUS', 'JCH_CLUB'], 'VGRAND_CH_RUS' => ['VCH_RUS', 'VCH_CLUB']];

    private const int RUSSIAN_STANDARD_CERTIFICATES = 4;

    private const int RUSSIAN_NO_INTERVAL_CERTIFICATES = 6;

    private const array RUSSIAN_SPECIAL_CERTIFICATE_RANKS = ['cacib', 'cac_rkf_special'];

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
    private function proofs(string $discipline, array $profile, array $credentials, int $at): array
    {
        $history = array_values(array_filter($credentials, fn (array $credential): bool => ($credential['discipline'] ?? '') === $discipline
            && ($credential['awarded_at'] ?? 0) <= $at));
        usort($history, fn (array $first, array $second): int => $first['awarded_at'] <=> $second['awarded_at']);
        $held = $profile['championships'] ?? [];
        $awards = [];
        $registered = ($profile['registered'] ?? false) && ($profile['recognized_rkf'] ?? false);
        $fullPedigree = $registered && ($profile['pedigree_complete'] ?? false);
        if ($discipline === 'conformation' && $fullPedigree) {
            $national = array_values(array_filter($history, fn (array $credential): bool => ($credential['awarded_at'] ?? 0) >= $at - $this->balance['regulations']['certificate_validity_months'] * PetAgeRules::SECONDS_PER_MONTH));
            foreach (self::NATIONAL_YOUTH_TITLE_RULES as $title => $count) {
                $credits = $this->credits($national, self::NATIONAL_CERTIFICATES[$title], $title);
                $this->grant($awards, $held, $title, $credits, $this->criteria->meets($credits, $count, $count));
            }
            $cac = $this->credits($national, 'CAC', 'CH_RUS');
            $allSpecial = array_values(array_filter($cac, fn (array $credential): bool => in_array($credential['rank'] ?? '', self::RUSSIAN_SPECIAL_CERTIFICATE_RANKS, true)));
            $adultEligible = $this->criteria->meets($cac, self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES)
                && (in_array('JCH_RUS', $held, true) || isset($awards['JCH_RUS']) || $this->criteria->span($cac) >= $this->intervalSeconds || $this->criteria->meets($allSpecial, self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES) || $this->criteria->meets($cac, self::RUSSIAN_NO_INTERVAL_CERTIFICATES, self::RUSSIAN_NO_INTERVAL_CERTIFICATES));
            $this->grant($awards, $held, 'CH_RUS', $cac, $adultEligible);
            foreach (self::RKF_TITLE_CERTIFICATES as $title => $certificate) {
                $receipts = $this->withCode($national, $certificate);
                $this->grant($awards, $held, $title, $receipts, $receipts !== []);
            }
            foreach (self::CLUB_TITLE_RULES as $title => [$certificate, $count, $monobreed]) {
                $receipts = $this->withCode($national, $certificate);
                $specialties = array_filter($receipts, fn (array $credential): bool => ($credential['rank'] ?? '') === 'specialty');
                $working = $title !== 'CH_CLUB' || ! ($profile['working_breed'] ?? false) || ($profile['working_certificate'] ?? false);
                $this->grant($awards, $held, $title, $receipts, $working && $this->criteria->meets($receipts, $count, $count) && count($specialties) >= $monobreed);
            }
            $available = [...$held, ...array_keys($awards)];
            foreach (self::RUSSIAN_GRAND_TITLE_COMPONENTS as $title => $required) {
                $this->grant($awards, $held, $title, $national, count(array_intersect($required, $available)) === count($required));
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
        $proofs = array_diff_key($this->proofs('conformation', $profile, $history, $at), self::RUSSIAN_GRAND_TITLE_COMPONENTS);
        $national = array_values(array_filter($history, fn (array $receipt): bool => $receipt['awarded_at'] >= $evidence->validAfter));
        foreach (self::NATIONAL_CERTIFICATES as $title => $certificate) {
            if (isset($proofs[$title])) {
                $proofs[$title] = $this->progressCreditSources($national, $proofs[$title], $certificate, $title);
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

        $validAfter = $at - $this->balance['regulations']['certificate_validity_months'] * PetAgeRules::SECONDS_PER_MONTH;
        $national = array_values(array_filter($history, fn (array $receipt): bool => $receipt['awarded_at'] >= $validAfter));
        $nationalGates = $this->criteria->profileRequirements($profile, 'rkf');
        $goals = [];
        foreach (self::NATIONAL_YOUTH_TITLE_RULES as $code => $count) {
            $certificate = self::NATIONAL_CERTIFICATES[$code];
            $receipts = $this->credits($national, $certificate, $code);
            $sources = $this->progressCreditSources($national, $receipts, $certificate, $code);
            $requirements = [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count)];
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $sources, $requirements,
                [$this->criteria->target($receipts, [$certificate], $count)],
                $this->criteria->excluded($history, $sources, [$certificate, 'R_'.$certificate], $validAfter))], $profile, $awards);
        }
        $receipts = $this->credits($national, 'CAC', 'CH_RUS');
        $sources = $this->progressCreditSources($national, $receipts, 'CAC', 'CH_RUS');
        $special = array_values(array_filter($receipts, fn (array $receipt): bool => in_array($receipt['rank'] ?? '', self::RUSSIAN_SPECIAL_CERTIFICATE_RANKS, true)));
        $specialSources = $this->progressCreditSources($national, $special, 'CAC', 'CH_RUS');
        $counts = $this->criteria->receiptRequirements($receipts, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES);
        $target = $this->criteria->target($receipts, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES);
        $interval = $this->criteria->interval($receipts, $this->intervalSeconds);
        $availableTitles = [...($profile['championships'] ?? []), ...array_column($awards, 'code')];
        $juniorProof = [];
        if (! in_array('JCH_RUS', $profile['championships'] ?? [], true) && in_array('JCH_RUS', array_column($awards, 'code'), true)) {
            $juniorProof = $this->progressCreditSources($national, $this->credits($national, 'JCAC', 'JCH_RUS'), 'JCAC', 'JCH_RUS');
        }
        $juniorTargets = $this->criteria->meets($receipts, self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES) ? [] : [$target];
        if (! in_array('JCH_RUS', $availableTitles, true)) {
            $juniorTargets[] = ['codes' => ['JCH_RUS']];
        }
        $paths = [
            $this->criteria->path('standard_interval', $sources, [...$nationalGates, ...$counts, $interval],
                [[...$target, 'notBefore' => $interval['ready_at'] ?? $at]]),
            $this->criteria->path('junior_champion', [...$sources, ...$juniorProof], [...$nationalGates, ...$counts,
                $this->criteria->requirement('titles', 'document', (int) in_array('JCH_RUS', $availableTitles, true), 1, ['JCH_RUS'])], $juniorTargets),
            $this->criteria->path('special_certificates', $specialSources, [...$nationalGates,
                ...$this->criteria->receiptRequirements($special, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES, self::RUSSIAN_STANDARD_CERTIFICATES)],
                array_map(fn (string $rank): array => [...$this->criteria->target($special, ['CAC'], self::RUSSIAN_STANDARD_CERTIFICATES), 'rank' => $rank], self::RUSSIAN_SPECIAL_CERTIFICATE_RANKS)),
            $this->criteria->path('six_certificates', $sources, [...$nationalGates,
                ...$this->criteria->receiptRequirements($receipts, ['CAC'], self::RUSSIAN_NO_INTERVAL_CERTIFICATES, self::RUSSIAN_NO_INTERVAL_CERTIFICATES)], [$this->criteria->target($receipts, ['CAC'], self::RUSSIAN_NO_INTERVAL_CERTIFICATES)]),
        ];
        $goals[] = $this->criteria->goal('CH_RUS', $paths, $profile, $awards);
        foreach (self::RKF_TITLE_CERTIFICATES as $code => $certificate) {
            $receipts = $this->withCode($national, $certificate);
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts,
                [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], 1)],
                [['codes' => [$certificate]]], $this->criteria->excluded($history, $receipts, [$certificate], $validAfter))], $profile, $awards);
        }
        foreach (self::CLUB_TITLE_RULES as $code => [$certificate, $count, $monobreed]) {
            $receipts = $this->withCode($national, $certificate);
            $specialties = array_values(array_filter($receipts, fn (array $receipt): bool => ($receipt['rank'] ?? '') === 'specialty'));
            $working = $code !== 'CH_CLUB' || ! ($profile['working_breed'] ?? false) || ($profile['working_certificate'] ?? false);
            $target = $this->criteria->target($receipts, [$certificate], $count);
            if (count($specialties) < $monobreed) {
                $target['rank'] = 'specialty';
            }
            $goals[] = $this->criteria->goal($code, [$this->criteria->path('standard', $receipts,
                [...$nationalGates, ...$this->criteria->receiptRequirements($receipts, [$certificate], $count, $count),
                    $this->criteria->requirement('specialty_certificates', 'count', count($specialties), $monobreed, [$certificate]),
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
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $credits
     * @return list<array<string,mixed>>
     */
    private function progressCreditSources(array $history, array $credits, string $code, string $champion): array
    {
        $unconverted = array_values(array_filter($this->withCode($history, 'R_'.$code),
            fn (array $receipt): bool => ! in_array($champion, $receipt['details']['winner_championships'] ?? [], true)));
        if (count($unconverted) >= 2 && in_array($unconverted[1]['title_id'], array_column($credits, 'title_id'), true)) {
            $credits[] = $unconverted[0];
        }

        return $credits;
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
     * @param  list<array<string,mixed>>  $history
     * @return list<array<string,mixed>>
     */
    private function credits(array $history, string $code, string $champion): array
    {
        $credits = $this->withCode($history, $code);
        $unconverted = [];
        foreach ($this->withCode($history, 'R_'.$code) as $reserve) {
            if (in_array($champion, $reserve['details']['winner_championships'] ?? [], true)) {
                $credits[] = $reserve;
            } else {
                $unconverted[] = $reserve;
            }
        }
        if (count($unconverted) >= 2) {
            $credits[] = $unconverted[1];
        }

        return $credits;
    }

    /**
     * @param  list<array<string,mixed>>  $history
     * @return list<array<string,mixed>>
     */
    private function withCode(array $history, string $code): array
    {
        return array_values(array_filter($history, fn (array $credential): bool => ($credential['code'] ?? '') === $code));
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
