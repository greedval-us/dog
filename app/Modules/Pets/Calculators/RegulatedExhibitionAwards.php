<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\EventTitleCredentialData;

/**
 * @phpstan-import-type Award from EventTitleCredentialData
 *
 * @phpstan-type ClassResult array{entry:array<string,mixed>,runner:array<string,mixed>|null}
 * @phpstan-type Classes array<string,ClassResult>
 */
final readonly class RegulatedExhibitionAwards
{
    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance) {}

    /**
     * @param  array<string,mixed>  $regulation
     * @param  list<array<string,mixed>>  $entries
     * @return list<Award>
     */
    public function calculate(array $regulation, array $entries): array
    {
        $awards = [];
        $breeds = $this->classWinners($entries, $awards);
        $bestOfBreeds = [];
        foreach ($breeds as $sexes) {
            $best = $this->judgeBreed($sexes, $regulation, $awards);
            if ($best !== null) {
                $bestOfBreeds[] = $best;
            }
        }
        if (($regulation['rank'] ?? '') !== 'specialty') {
            array_push($awards, ...$this->finalAwards($bestOfBreeds));
        }

        return $awards;
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @param  list<Award>  $awards
     * @return array<int,array<string,Classes>>
     */
    private function classWinners(array $entries, array &$awards): array
    {
        $rings = [];
        foreach ($entries as $entry) {
            if (! ($entry['result']['eliminated'] ?? false) && in_array($entry['result']['grade'] ?? '', ['excellent', 'very_good', 'good'], true)) {
                $awards[] = $this->award($entry, 'SHOW_GRADE', 'qualification', ['grade' => $entry['result']['grade'], 'age_months' => $entry['snapshot']['age_months'] ?? null]);
            }
            if (($entry['result']['eliminated'] ?? false) || ! ($entry['result']['qualified'] ?? false)) {
                continue;
            }
            $profile = $this->profile($entry);
            $class = $entry['plan']['exhibition_class'] ?? 'progeny';
            $rings[($profile['breed_id'] ?? 0).':'.($profile['sex'] ?? 'male').':'.$class][] = $entry;
        }
        $breeds = [];
        foreach ($rings as $participants) {
            $participants = $this->sorted($participants);
            foreach (array_slice($participants, 0, $this->balance['regulations']['shows']['placements']) as $index => $entry) {
                $awards[] = $this->award($entry, 'PLACE_'.($index + 1), 'placement', ['place' => $index + 1, 'class' => $entry['plan']['exhibition_class'] ?? 'progeny']);
            }
            $first = $participants[0];
            if (! in_array($first['result']['grade'] ?? '', ['excellent', 'very_promising'], true)) {
                continue;
            }
            $awards[] = $this->award($first, 'CW', 'comparison');
            $profile = $this->profile($first);
            $class = $first['plan']['exhibition_class'] ?? 'progeny';
            $breeds[$profile['breed_id'] ?? 0][$profile['sex'] ?? 'male'][$class] = [
                'entry' => $first,
                'runner' => ($participants[1]['result']['grade'] ?? '') === 'excellent' ? $participants[1] : null,
            ];
        }

        return $breeds;
    }

    /**
     * @param  array<string,Classes>  $sexes
     * @param  array<string,mixed>  $regulation
     * @param  list<Award>  $awards
     * @return array<string,mixed>|null
     */
    private function judgeBreed(array $sexes, array $regulation, array &$awards): ?array
    {
        $rank = $regulation['rank'] ?? 'qualifying';
        $certificateShow = in_array($rank, ['cac_cf', 'cac_rkf', 'cac_rkf_special', 'cacib', 'specialty'], true);
        $nationalShow = $certificateShow && ($regulation['country'] ?? 'RU') === 'RU';
        $breedCandidates = [];
        $young = [];
        foreach ($sexes as $sex => $classes) {
            $adult = $this->adultWinners($classes);
            if ($adult !== []) {
                $best = $adult[0];
                $breedCandidates[] = $best;
                $awards[] = $this->award($best, $sex === 'male' ? 'BEST_MALE' : 'BEST_FEMALE', 'comparison');
                if ($certificateShow) {
                    array_push($awards, ...$this->adultCertificates($adult, $classes, $regulation, $nationalShow));
                }
            }
            foreach (['baby', 'puppy', 'junior', 'veteran'] as $class) {
                if (! isset($classes[$class])) {
                    continue;
                }
                $entry = $classes[$class]['entry'];
                $young[$class][] = $entry;
                if (in_array($class, ['junior', 'veteran'], true)) {
                    $breedCandidates[] = $entry;
                    if ($certificateShow && $this->certificateEligible($entry, $regulation)) {
                        array_push($awards, ...$this->ageClassCertificates($class, $classes[$class], $regulation, $nationalShow));
                    }
                }
            }
        }
        foreach ($young as $class => $candidates) {
            $awards[] = $this->award($this->sorted($candidates)[0], 'BEST_'.strtoupper($class), 'comparison');
        }

        return $this->bestOfBreed($breedCandidates, $awards);
    }

    /**
     * @param  Classes  $classes
     * @return list<array<string,mixed>>
     */
    private function adultWinners(array $classes): array
    {
        $adult = [];
        foreach (['intermediate', 'open', 'working', 'champion', 'club_champion'] as $class) {
            if (isset($classes[$class])) {
                $adult[] = $classes[$class]['entry'];
            }
        }

        return $this->sorted($adult);
    }

    /**
     * @param  list<array<string,mixed>>  $breedCandidates
     * @param  list<Award>  $awards
     * @return array<string,mixed>|null
     */
    private function bestOfBreed(array $breedCandidates, array &$awards): ?array
    {
        $candidates = $this->sorted($breedCandidates);
        if ($candidates === []) {
            return null;
        }
        $bob = $candidates[0];
        $awards[] = $this->award($bob, 'BOB', 'comparison');
        $opposite = array_values(array_filter($candidates, fn (array $entry): bool => ($this->profile($entry)['sex'] ?? '') !== ($this->profile($bob)['sex'] ?? '')));
        if ($opposite !== []) {
            $awards[] = $this->award($opposite[0], 'BOS', 'comparison');
        }

        return $bob;
    }

    /**
     * @param  non-empty-list<array<string,mixed>>  $adult
     * @param  Classes  $classes
     * @param  array<string,mixed>  $regulation
     * @return list<Award>
     */
    private function adultCertificates(array $adult, array $classes, array $regulation, bool $nationalShow): array
    {
        $awards = [];
        $best = $adult[0];
        $rank = $regulation['rank'];
        if ($nationalShow) {
            $perClass = in_array($rank, ['cacib', 'cac_rkf_special'], true);
            $certificate = $rank === 'specialty' ? 'KCHK' : 'CAC';
            $certificateAdults = array_values(array_filter($adult, fn (array $entry): bool => ($entry['plan']['exhibition_class'] ?? '') !== 'club_champion'));
            $certificateWinners = $perClass ? $certificateAdults : array_slice($certificateAdults, 0, 1);
            foreach ($certificateWinners as $winner) {
                if (! $this->certificateEligible($winner, $regulation)) {
                    continue;
                }
                $awards[] = $this->award($winner, $certificate, 'certificate');
                $reserve = $this->reserve($winner, $classes, $perClass ? [] : array_slice($certificateAdults, 1));
                if ($reserve !== null && $this->certificateEligible($reserve, $regulation)) {
                    $awards[] = $this->reserveAward($reserve, $winner, $certificate);
                }
            }
            if (in_array($rank, ['cac_rkf', 'cac_rkf_special', 'cacib'], true) && $this->certificateEligible($best, $regulation)) {
                $awards[] = $this->award($best, 'CH_RKF_CERT', 'certificate');
            }
        }
        if ($rank === 'cacib' && $this->internationalEligible($best)) {
            $awards[] = $this->award($best, 'CACIB', 'certificate');
            $reserve = $this->reserve($best, $classes, array_slice($adult, 1));
            if ($reserve !== null && $this->internationalEligible($reserve)) {
                $awards[] = $this->reserveAward($reserve, $best, 'CACIB');
            }
        }

        return $awards;
    }

    /**
     * @param  array<string,mixed>  $winner
     * @param  Classes  $classes
     * @param  list<array<string,mixed>>  $candidates
     * @return array<string,mixed>|null
     */
    private function reserve(array $winner, array $classes, array $candidates): ?array
    {
        $class = $winner['plan']['exhibition_class'];
        if (isset($classes[$class]['runner'])) {
            $candidates[] = $classes[$class]['runner'];
        }

        return $this->sorted($candidates)[0] ?? null;
    }

    /**
     * @param  array<string,mixed>  $reserve
     * @param  array<string,mixed>  $winner
     * @return Award
     */
    private function reserveAward(array $reserve, array $winner, string $code): array
    {
        return $this->award($reserve, 'R_'.$code, 'certificate', ['winner_championships' => $this->profile($winner)['championships'] ?? []]);
    }

    /**
     * @param  ClassResult  $result
     * @param  array<string,mixed>  $regulation
     * @return list<Award>
     */
    private function ageClassCertificates(string $class, array $result, array $regulation, bool $nationalShow): array
    {
        $awards = [];
        $entry = $result['entry'];
        $rank = $regulation['rank'];
        $prefix = $class === 'junior' ? 'J' : 'V';
        if ($nationalShow) {
            $code = $prefix.($rank === 'specialty' ? 'KCHK' : 'CAC');
            $awards[] = $this->award($entry, $code, 'certificate');
            $reserve = $result['runner'];
            if ($reserve !== null && $this->certificateEligible($reserve, $regulation)) {
                $awards[] = $this->reserveAward($reserve, $entry, $code);
            }
            if (in_array($rank, ['cac_rkf', 'cac_rkf_special', 'cacib'], true)) {
                $awards[] = $this->award($entry, $prefix.'CH_RKF_CERT', 'certificate');
            }
        }
        if ($rank === 'cacib' && $this->internationalEligible($entry)) {
            $awards[] = $this->award($entry, 'CACIB_'.$prefix, 'certificate');
        }

        return $awards;
    }

    /**
     * @param  list<array<string,mixed>>  $bestOfBreeds
     * @return list<Award>
     */
    private function finalAwards(array $bestOfBreeds): array
    {
        $awards = [];
        $groups = [];
        foreach ($bestOfBreeds as $entry) {
            $group = $this->profile($entry)['fci_group'] ?? null;
            if (is_int($group) && $group >= 1 && $group <= 10) {
                $groups[$group][] = $entry;
            }
        }
        $finalists = [];
        foreach ($groups as $group => $candidates) {
            $ordered = $this->sorted($candidates);
            foreach (array_slice($ordered, 0, $this->balance['regulations']['shows']['final_placements']) as $index => $entry) {
                $awards[] = $this->award($entry, 'BIG_'.($index + 1), 'comparison', ['place' => $index + 1, 'group' => $group]);
            }
            $finalists[] = $ordered[0];
        }
        foreach (array_slice($this->sorted($finalists), 0, $this->balance['regulations']['shows']['final_placements']) as $index => $entry) {
            $awards[] = $this->award($entry, 'BIS_'.($index + 1), 'comparison', ['place' => $index + 1]);
        }

        return $awards;
    }

    /**
     * @param  array<string,mixed>  $entry
     * @return array<string,mixed>
     */
    private function profile(array $entry): array
    {
        return $entry['snapshot']['profile'] ?? $entry['snapshot'];
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @return list<array<string,mixed>>
     */
    private function sorted(array $entries): array
    {
        usort($entries, fn (array $first, array $second): int => ($second['result']['score'] <=> $first['result']['score']) ?: (($first['rank'] ?? PHP_INT_MAX) <=> ($second['rank'] ?? PHP_INT_MAX)) ?: ($first['id'] <=> $second['id']));

        return $entries;
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $regulation
     */
    private function certificateEligible(array $entry, array $regulation): bool
    {
        $profile = $this->profile($entry);

        return ($profile['registered'] ?? false) && ($profile[($regulation['system'] ?? 'rkf') === 'fci' ? 'recognized_fci' : 'recognized_rkf'] ?? false);
    }

    /** @param array<string,mixed> $entry */
    private function internationalEligible(array $entry): bool
    {
        $profile = $this->profile($entry);

        return ($profile['recognized_fci'] ?? false) && ($profile['registered'] ?? false) && ($profile['pedigree_complete'] ?? false);
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>  $details
     * @return Award
     */
    private function award(array $entry, string $code, string $kind, array $details = []): array
    {
        return ['entry_id' => $entry['id'], 'code' => $code, 'kind' => $kind, 'details' => $details];
    }
}
