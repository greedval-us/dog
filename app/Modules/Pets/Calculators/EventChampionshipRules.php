<?php

namespace App\Modules\Pets\Calculators;

final readonly class EventChampionshipRules
{
    public const array NATIONAL_CERTIFICATES = NationalShowEvidence::CERTIFICATES;

    private NationalShowChampionships $national;

    private LegacySportChampionships $legacySports;

    private InternationalChampionships $international;

    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private ChampionshipProgress $criteria = new ChampionshipProgress)
    {
        $intervalSeconds = $balance['regulations']['championship_interval_months'] * PetAgeRules::SECONDS_PER_MONTH;
        $this->national = new NationalShowChampionships($criteria, $intervalSeconds);
        $this->legacySports = new LegacySportChampionships($criteria);
        $this->international = new InternationalChampionships($criteria, $intervalSeconds);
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
            $awards = $this->national->proofs($profile, $national);
        } elseif ($registered && $discipline !== 'conformation') {
            $awards = $this->legacySports->proofs($discipline, $history);
        }
        $awards += $this->international->proofs($discipline, $profile, $history, $credentials, $at);

        return array_filter($awards, static fn (array $proof, string $code): bool => $proof !== [] && ! in_array($code, $held, true), ARRAY_FILTER_USE_BOTH);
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
        $proofs = array_diff_key($this->proofs('conformation', $profile, $history, $at, $national), NationalShowChampionships::RUSSIAN_GRAND_TITLE_COMPONENTS);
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
        if ($discipline === 'agility') {
            return $this->international->progress($discipline, $profile, $history, $credentials, $at, $awards);
        }

        return $this->showProgress($profile, $history, $awards, $at);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $history
     * @param  list<array<string,mixed>>  $awards
     * @return list<array<string,mixed>>
     */
    public function showProgress(array $profile, array $history, array $awards, int $at): array
    {
        return [
            ...$this->national->progress($profile, $history, $awards, $at, NationalShowEvidence::validAfter($this->balance, $at)),
            ...$this->international->progress('conformation', $profile, $history, $history, $at, $awards),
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
}
