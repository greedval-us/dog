<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\DTO\EventTitleCredentialData;

/**
 * @phpstan-import-type Credential from EventTitleCredentialData
 *
 * @phpstan-type WinnerExchange array{title:string,path:string,shows:array<string,string>,certificate:string,winner:Credential|null,others:list<Credential>}
 */
final readonly class SpecialExhibitionEvidence
{
    public const array GRAND_SHOWS = ['eurasia', 'russia'];

    /** @var list<Credential> */
    public array $history;

    /** @var array<string,array<int,Credential>> */
    private array $nationalByCode;

    /** @var list<Credential> */
    private array $championships;

    /** @var array<string,array<int,true>> */
    private array $used;

    /** @var list<Credential> */
    public array $standardHistory;

    /** @var array<string,mixed> */
    public array $standardProfile;

    public int $validAfter;

    /** @var WinnerExchange */
    public array $nationalWinner;

    /** @var WinnerExchange */
    public array $clubWinner;

    /** @var array<string,list<string>> */
    public array $grandTitles;

    /** @var array<string,ExhibitionLegWinners> */
    public array $legWinners;

    /**
     * @param  array<string,mixed>  $balance
     * @param  list<Credential>  $credentials
     * @param  array<string,mixed>  $profile
     */
    public function __construct(private array $balance, array $credentials, int $at, array $profile)
    {
        $history = array_values(array_filter($credentials, static fn (array $receipt): bool => self::isShowDocument($receipt, $at)));
        usort($history, fn (array $first, array $second): int => [$first['awarded_at'], $first['title_id']] <=> [$second['awarded_at'], $second['title_id']]);
        $this->history = $history;
        $this->used = $this->indexUsedProof($history);
        $this->validAfter = NationalShowEvidence::validAfter($balance, $at);
        $byCode = [];
        $championships = [];
        foreach ($history as $position => $receipt) {
            if (($receipt['country'] ?? '') === 'RU' && $receipt['awarded_at'] >= $this->validAfter) {
                $byCode[$receipt['code']][$position] = $receipt;
            }
            if (($receipt['kind'] ?? '') === 'championship') {
                $championships[] = $receipt;
            }
        }
        $this->nationalByCode = $byCode;
        $legWinners = [];
        foreach ($balance['special_exhibitions']['absolute_winners'] ?? [] as $code => $policy) {
            $legWinners[$code] = new ExhibitionLegWinners($this->legWinners($code, $policy), $policy);
        }
        $this->legWinners = $legWinners;
        $this->championships = $championships;
        $hasClub = (bool) ($profile['has_nkp'] ?? true);
        if (! $hasClub) {
            $clubCodes = [...array_column(NationalShowEvidence::CLUB_RULES, 0), ...array_keys(NationalShowEvidence::CLUB_RULES)];
            $history = array_values(array_filter($history, fn (array $receipt): bool => ! in_array($receipt['code'], $clubCodes, true)));
            $profile['championships'] = array_values(array_diff($profile['championships'] ?? [], $clubCodes));
        }
        $this->standardProfile = $profile;
        $this->standardHistory = $this->legacyReceipts($history);
        $component = $hasClub ? 'CLUB' : 'BREED';
        $this->grandTitles = [
            'GRAND_CH_RUS' => ['CH_RUS', 'CH_'.$component],
            'JGRAND_CH_RUS' => ['JCH_RUS', 'JCH_'.$component],
            'VGRAND_CH_RUS' => ['VCH_RUS', 'VCH_'.$component],
        ];
        $this->nationalWinner = $this->winnerExchange('CH_RUS', 'named_winner_and_other_cac', $this->nationalWinnerShows(), 'CAC');
        $this->clubWinner = $this->winnerExchange(
            'CH_'.$component, 'annual_winner_and_other_club_certificate',
            [$component.'_WINNER' => $hasClub ? 'national_club' : 'national_breed'],
            $hasClub ? 'KCHK' : 'KCHP',
        );
    }

    /** @param array{discipline?:string,awarded_at?:int,title_id?:int,...} $receipt */
    private static function isShowDocument(array $receipt, int $at): bool
    {
        return ($receipt['discipline'] ?? '') === 'conformation'
            && ($receipt['awarded_at'] ?? PHP_INT_MAX) <= $at
            && ($receipt['title_id'] ?? 0) > 0;
    }

    /** @return array<string,string> */
    private function nationalWinnerShows(): array
    {
        $policies = $this->balance['special_exhibitions'] ?? [];
        $shows = [];
        foreach ($policies['national_exchanges']['winner_codes'] ?? [] as $code) {
            foreach ($policies['shows'] ?? [] as $series => $show) {
                if (in_array($code, $show['winner'] ?? [], true)) {
                    $shows[$code] = $series;
                    break;
                }
            }
        }

        return $shows;
    }

    /**
     * Prefer the first winner with compatible evidence. Retain partial evidence for the progress view.
     *
     * @param  array<string,string>  $shows
     * @return WinnerExchange
     */
    private function winnerExchange(string $title, string $path, array $shows, string $certificate): array
    {
        $certificates = $this->certificates($certificate);
        $winner = null;
        $others = $certificates;
        foreach ($this->nationalReceipts(array_keys($shows)) as $candidate) {
            $series = $shows[$candidate['code']] ?? null;
            if ($series === null || ! $this->special($candidate, $series)) {
                continue;
            }
            $winner ??= $candidate;
            $others = array_values(array_filter($certificates, fn (array $receipt): bool => $receipt['entry_id'] !== $candidate['entry_id'] && $this->differentJudge($candidate, $receipt)));
            if ($others !== []) {
                $winner = $candidate;
                break;
            }
        }

        return [
            'title' => $title, 'path' => $path, 'shows' => $shows, 'certificate' => $certificate,
            'winner' => $winner, 'others' => $others,
        ];
    }

    /** @return list<Credential> */
    public function certificates(string $certificate, bool $doubled = false): array
    {
        $receipts = array_values($this->nationalByCode[$certificate] ?? []);

        return $doubled ? array_values(array_filter($receipts, fn (array $receipt): bool => $this->doubled($receipt, $certificate))) : $receipts;
    }

    /** @return list<Credential> */
    public function grandCertificates(string $code, string $certificate): array
    {
        return array_values(array_filter($this->nationalReceipts([$certificate], $code), function (array $receipt): bool {
            $series = $receipt['details']['specialShow'] ?? null;

            return in_array($series, self::GRAND_SHOWS, true) && $this->special($receipt, $series);
        }));
    }

    /**
     * @param  array<string,mixed>  $policy
     * @return list<Credential>
     */
    private function legWinners(string $code, array $policy): array
    {
        return array_values(array_filter($this->nationalReceipts($policy['codes'], $code), fn (array $receipt): bool => $this->special($receipt, $policy['series'])));
    }

    /**
     * @param  list<string>  $required
     * @return list<Credential>
     */
    public function championships(array $required, ?string $purpose = null): array
    {
        if ($purpose === null) {
            return array_values(array_filter($this->championships, fn (array $receipt): bool => in_array($receipt['code'], $required, true)));
        }

        return array_values(array_filter($this->nationalReceipts($required, $purpose), fn (array $receipt): bool => ($receipt['kind'] ?? '') === 'championship'));
    }

    /**
     * @param  list<string>  $required
     * @return list<Credential>
     */
    public function championshipProof(array $required, ?string $purpose = null): array
    {
        $proof = [];
        foreach ($this->championships($required, $purpose) as $receipt) {
            $proof[$receipt['code']] ??= $receipt;
        }

        return count($proof) === count($required) ? array_values($proof) : [];
    }

    /** @return list<string> */
    public function doubledShows(string $certificate): array
    {
        $shows = [];
        foreach ($this->balance['special_exhibitions']['shows'] ?? [] as $series => $policy) {
            if (in_array($certificate, $policy['double_certificates'], true)) {
                $shows[] = $series;
            }
        }

        return $shows;
    }

    /** @param Credential $receipt */
    private function special(array $receipt, string $series): bool
    {
        $policy = $this->balance['special_exhibitions']['shows'][$series] ?? null;
        $details = $receipt['details'] ?? [];

        return is_array($policy) && RegulatedEventRules::usesExpandedRegulation($receipt['regulation_version'] ?? 1) && ($receipt['country'] ?? '') === 'RU'
            && ($receipt['rank'] ?? '') === $policy['rank'] && ($details['specialShow'] ?? '') === $series
            && in_array($details['showLeg'] ?? '', $policy['legs'], true) && is_int($details['showYear'] ?? null)
            && is_string($details['showEdition'] ?? null)
            && preg_match('/^'.preg_quote((string) $details['showYear'], '/').'-(0[1-9]|1[0-2])$/D', $details['showEdition']) === 1;
    }

    /** @param Credential $receipt */
    private function doubled(array $receipt, string $certificate): bool
    {
        $series = $receipt['details']['specialShow'] ?? null;

        return is_string($series) && in_array($certificate, $this->balance['special_exhibitions']['shows'][$series]['double_certificates'] ?? [], true)
            && $this->special($receipt, $series);
    }

    public function doubledCertificateCount(): int
    {
        return $this->balance['special_exhibitions']['national_exchanges']['double_count'] ?? 2;
    }

    /** @param list<Credential> $receipts
     * @return list<Credential>
     */
    public function distinctProof(array $receipts, int $count): array
    {
        $proof = [];
        $judges = [];
        $entries = [];
        foreach ($receipts as $receipt) {
            $judge = $receipt['judgeId'] ?? null;
            if (! is_string($judge) || $judge === '' || isset($judges[$judge]) || isset($entries[$receipt['entry_id']])) {
                continue;
            }
            $proof[] = $receipt;
            $judges[$judge] = true;
            $entries[$receipt['entry_id']] = true;
            if (count($proof) === $count) {
                return $proof;
            }
        }

        return [];
    }

    /** @param Credential $first
     * @param  Credential  $second
     */
    private function differentJudge(array $first, array $second): bool
    {
        return is_string($first['judgeId'] ?? null) && $first['judgeId'] !== ''
            && is_string($second['judgeId'] ?? null) && $second['judgeId'] !== '' && $first['judgeId'] !== $second['judgeId'];
    }

    /**
     * @param  list<string>  $codes
     * @return list<Credential>
     */
    private function nationalReceipts(array $codes, ?string $purpose = null): array
    {
        $receipts = [];
        foreach ($codes as $code) {
            $receipts += $this->nationalByCode[$code] ?? [];
        }
        if (count($codes) > 1) {
            ksort($receipts, SORT_NUMERIC);
        }
        $used = $purpose === null ? [] : ($this->used[$purpose] ?? []);

        return array_values($used === [] ? $receipts : array_filter($receipts, fn (array $receipt): bool => ! isset($used[$receipt['title_id']])));
    }

    /** @return list<int> */
    public function usedIds(string $purpose): array
    {
        return array_keys($this->used[$purpose] ?? []);
    }

    /**
     * @param  list<Credential>  $history
     * @return array<string,array<int,true>>
     */
    private function indexUsedProof(array $history): array
    {
        $used = [];
        foreach ($history as $receipt) {
            foreach ($receipt['details']['used_for'] ?? [] as $purpose) {
                if (is_string($purpose) && str_starts_with($purpose, 'show:')) {
                    $used[substr($purpose, 5)][$receipt['title_id']] = true;
                }
            }
            if (($receipt['kind'] ?? '') !== 'championship') {
                continue;
            }
            $purpose = $receipt['details']['proof_purpose'] ?? $receipt['code'];
            $code = str_starts_with($purpose, 'show:') ? substr($purpose, 5) : $purpose;
            foreach ($receipt['details']['credential_title_ids'] ?? [] as $id) {
                $used[$code][$id] = true;
            }
        }

        return $used;
    }

    /** @param list<Credential> $history
     * @return list<Credential>
     */
    private function legacyReceipts(array $history): array
    {
        $receipts = [];
        $reserveCodes = array_map(fn (string $code): string => 'R_'.$code, NationalShowEvidence::CERTIFICATES);
        $nationalCodes = array_flip([...array_values(NationalShowEvidence::CERTIFICATES), ...array_values($reserveCodes),
            ...array_values(NationalShowEvidence::RKF_CERTIFICATES), ...array_column(NationalShowEvidence::CLUB_RULES, 0)]);
        foreach ($history as $receipt) {
            if (isset($nationalCodes[$receipt['code']]) && ($receipt['country'] ?? '') !== 'RU') {
                continue;
            }
            if (in_array($receipt['code'], $reserveCodes, true) && $this->doubled($receipt, substr($receipt['code'], 2))) {
                $receipt['code'] = substr($receipt['code'], 2);
            }
            $receipts[] = $receipt;
        }

        return $receipts;
    }
}
