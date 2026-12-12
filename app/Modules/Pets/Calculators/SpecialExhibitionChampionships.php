<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\EventTitleCredentialData;

/**
 * @phpstan-import-type Credential from EventTitleCredentialData
 * @phpstan-import-type Award from EventTitleCredentialData
 */
final readonly class SpecialExhibitionChampionships
{
    public const array BREED_TITLE_RULES = ['CH_BREED' => ['KCHP', 4], 'JCH_BREED' => ['JKCHP', 3], 'VCH_BREED' => ['VKCHP', 3]];

    /** @param array<string,mixed> $balance */
    public function __construct(private EventChampionshipRules $legacy, private array $balance, private ChampionshipProgress $criteria = new ChampionshipProgress) {}

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<Credential>  $credentials
     * @return list<Award>
     */
    public function calculate(array $profile, array $credentials, int $at): array
    {
        return $this->awards($profile, new SpecialExhibitionEvidence($this->balance, $credentials, $at, $profile), $at);
    }

    /**
     * @param  array<string,mixed>  $profile
     * @return list<Award>
     */
    private function awards(array $profile, SpecialExhibitionEvidence $evidence, int $at): array
    {
        $history = $evidence->history;
        $awards = [];
        foreach ($this->legacy->standardShowProofs($evidence, $at) as $code => $proof) {
            $this->grant($awards, $history, $profile, $code, $proof, 'standard', '');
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
            foreach ($evidence->legWinners[$code]->pairs as $edition => $pair) {
                $this->grant($awards, $history, $profile, $code, $pair, 'paired_show_winners', 'edition:'.$edition,
                    ['showYear' => $pair[0]['details']['showYear'], 'showEdition' => $edition, 'specialShow' => $policy['series']]);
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
     * @param  list<Credential>  $credentials
     * @return list<array<string,mixed>>
     */
    public function progress(array $profile, array $credentials, int $at): array
    {
        $evidence = new SpecialExhibitionEvidence($this->balance, $credentials, $at, $profile);
        $awards = $this->awards($profile, $evidence, $at);
        $standardAwards = array_values(array_filter($awards, static fn (array $award): bool => $award['details']['exchange_path'] === 'standard'));
        $standardGoals = $this->legacy->showProgress($evidence->standardProfile, $evidence->standardHistory, $standardAwards, $at);
        $progress = new SpecialExhibitionProgress($this->criteria, $evidence, $profile, $awards);

        return $progress->goals($standardGoals, $this->balance['special_exhibitions'] ?? []);
    }

    /**
     * @param  list<Award>  $awards
     * @param  array<string,mixed>  $profile
     */
    private function nationalExchanges(array &$awards, SpecialExhibitionEvidence $evidence, array $profile): void
    {
        $history = $evidence->history;
        foreach (EventChampionshipRules::NATIONAL_CERTIFICATES as $code => $certificate) {
            $receipts = $evidence->certificates($certificate, doubled: true);
            $proof = $evidence->distinctProof($receipts, $evidence->doubledCertificateCount());
            $this->grant($awards, $history, $profile, $code, $proof, 'two_doubled_certificates', '');
        }
        $working = NationalShowEvidence::meetsWorkingRequirement($profile, true);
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

    /** @param list<Award> $awards
     * @param  list<Credential>  $history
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
        $awards[] = $this->award($proof[array_key_last($proof)]['entry_id'], $code, $scope, $proof, $path, $details);
    }

    /**
     * @param  non-empty-list<array<string,mixed>>  $proof
     * @param  array<string,mixed>  $details
     * @return Award
     */
    private function award(int $entryId, string $code, string $scope, array $proof, string $path, array $details): array
    {
        return ['entry_id' => $entryId, 'code' => $code, 'kind' => 'championship', 'scope_key' => $scope,
            'details' => [...$details, 'credential_title_ids' => array_values(array_unique(array_column($proof, 'title_id'))),
                'credential_entry_ids' => array_values(array_unique(array_column($proof, 'entry_id'))), 'exchange_path' => $path, 'proof_purpose' => 'show:'.$code,
                'source_url' => InternationalChampionships::isShowTitle($code)
                    ? $this->balance['sources'][InternationalChampionships::SHOW_SOURCE]
                    : ($this->balance['special_exhibitions']['sources']['titles'] ?? null)]];
    }
}
