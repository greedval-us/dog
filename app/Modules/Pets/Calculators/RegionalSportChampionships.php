<?php

namespace App\Modules\Pets\Calculators;

/** @phpstan-import-type ExchangeRule from SportChampionshipProof */
final class RegionalSportChampionships
{
    public const array REQUIRED_DOCUMENTS = ['registered', 'recognized_rkf'];

    /** @param array<string,mixed> $balance */
    public function __construct(private array $balance, private SportChampionshipProof $proofs = new SportChampionshipProof) {}

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function calculate(string $discipline, array $profile, array $credentials, int $at): array
    {
        $certificate = $this->balance['certificate_codes'][$discipline] ?? null;
        if (! is_string($certificate) || ! $this->eligibleProfile($profile)) {
            return [];
        }
        $evidence = new RegionalSportEvidence($discipline, $credentials, $at);
        $available = $evidence->available;
        $held = $evidence->held;
        $awards = [];
        $regions = [];
        foreach ($this->withCodes($available, ['REG_'.$certificate], 'certificate') as $credential) {
            if (RegulatedEventRules::usesExpandedRegulation($credential['regulation_version'] ?? 1) && $credential['region'] !== '') {
                $regions[$credential['region']][] = $credential;
            }
        }
        foreach ($regions as $region => $regional) {
            while (($proof = $this->proofs->matchRule($regional, $this->regionalRule($certificate))['proof']) !== []) {
                $ids = array_column($proof, 'title_id');
                $sortedIds = $ids;
                sort($sortedIds, SORT_NUMERIC);
                $scope = 'region:'.$region.':issue:'.hash('sha256', implode(',', $sortedIds));
                $awards[] = $this->award('SPORT_REGIONAL_CH', $proof, 'regional_3_certificates', $scope, ['region' => $region]);
                $regional = array_values(array_filter($regional, fn (array $credential): bool => ! in_array($credential['title_id'], $ids, true)));
            }
        }
        if (! in_array('SPORT_NATIONAL_CH', $held, true)) {
            foreach ($this->nationalPaths($certificate) as $path => $rule) {
                $proof = $this->proofs->matchRule($available, $rule)['proof'];
                if ($proof !== []) {
                    $awards[] = $this->award('SPORT_NATIONAL_CH', $proof, 'national_'.$path);
                    break;
                }
            }
        }
        if (! in_array('SPORT_BREED_CH', $held, true)) {
            $proof = $this->proofs->matchRule($available, $this->breedRule($certificate))['proof'];
            if ($proof !== []) {
                $awards[] = $this->award('SPORT_BREED_CH', $proof, 'breed_3_certificates');
            }
        }

        return $awards;
    }

    /**
     * @param  array<string,mixed>  $profile
     * @param  list<array<string,mixed>>  $credentials
     * @return list<array<string,mixed>>
     */
    public function progress(string $discipline, array $profile, array $credentials, int $at): array
    {
        $certificate = $this->balance['certificate_codes'][$discipline] ?? null;
        if (! is_string($certificate)) {
            return [];
        }
        $progress = new RegionalSportProgress(new RegionalSportEvidence($discipline, $credentials, $at), $this->proofs, $profile);

        return $progress->goals($certificate, $this->regionalRule($certificate), $this->nationalPaths($certificate), $this->breedRule($certificate));
    }

    /** @param array<string,mixed> $profile */
    private function eligibleProfile(array $profile): bool
    {
        foreach (self::REQUIRED_DOCUMENTS as $key) {
            if (! ($profile[$key] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /** @return ExchangeRule */
    private function regionalRule(string $certificate): array
    {
        return ['counts' => ['REG_'.$certificate => 3], 'judges' => 2, 'regions' => 0];
    }

    /** @return ExchangeRule */
    private function breedRule(string $certificate): array
    {
        return ['counts' => [$certificate.'_BREED' => 3], 'judges' => 2, 'regions' => 0];
    }

    /** @return array<int,ExchangeRule> */
    private function nationalPaths(string $certificate): array
    {
        $paths = $this->balance['national_paths'];
        foreach ($paths as &$rule) {
            if (isset($rule['counts']['certificate'])) {
                $rule['counts'][$certificate] = $rule['counts']['certificate'];
                unset($rule['counts']['certificate']);
            }
        }
        unset($rule);

        return $paths;
    }

    /**
     * @param  list<array<string,mixed>>  $history
     * @param  list<string>  $codes
     * @return list<array<string,mixed>>
     */
    private function withCodes(array $history, array $codes, string $kind): array
    {
        return array_values(array_filter($history, fn (array $credential): bool => ($credential['kind'] ?? '') === $kind && in_array($credential['code'], $codes, true)));
    }

    /**
     * @param  non-empty-list<array<string,mixed>>  $proof
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function award(string $code, array $proof, string $path, string $scope = '', array $details = []): array
    {
        $last = $proof[array_key_last($proof)];

        return ['entry_id' => $last['entry_id'], 'code' => $code, 'kind' => 'championship', 'scope_key' => $scope,
            'details' => [...$details, 'credential_title_ids' => array_map(fn (array $credential): int => (int) $credential['title_id'], $proof),
                'credential_entry_ids' => array_values(array_unique(array_column($proof, 'entry_id'))), 'exchange_path' => $path,
                'proof_purpose' => 'sport_exchange', 'policy_version' => 2, 'source_keys' => $this->balance['source_keys'] ?? ['rkf_sport_titles']]];
    }
}
