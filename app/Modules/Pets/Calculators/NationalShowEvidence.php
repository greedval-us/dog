<?php

namespace App\Modules\Pets\Calculators;

final readonly class NationalShowEvidence
{
    public const array CERTIFICATES = ['CH_RUS' => 'CAC', 'JCH_RUS' => 'JCAC', 'VCH_RUS' => 'VCAC'];

    public const array RKF_CERTIFICATES = ['CH_RKF' => 'CH_RKF_CERT', 'JCH_RKF' => 'JCH_RKF_CERT', 'VCH_RKF' => 'VCH_RKF_CERT'];

    public const array CLUB_RULES = ['CH_CLUB' => ['KCHK', 4, 2], 'JCH_CLUB' => ['JKCHK', 3, 1], 'VCH_CLUB' => ['VKCHK', 3, 1]];

    public const array SPECIAL_RANKS = ['cacib', 'cac_rkf_special'];

    /** @var list<array<string,mixed>> */
    public array $receipts;

    /** @var array<string,list<array<string,mixed>>> */
    private array $byCode;

    /** @var array<string,list<array<string,mixed>>> */
    private array $credits;

    /** @var array<string,array{array<string,mixed>,array<string,mixed>}> */
    private array $reservePairs;

    /**
     * A reserve behind an existing champion counts directly. The first two other
     * reserves supply one credit dated to the second receipt, with both IDs as proof.
     *
     * @param  list<array<string,mixed>>  $history
     */
    public function __construct(array $history, int $validAfter)
    {
        $this->receipts = array_values(array_filter($history, fn (array $receipt): bool => ($receipt['awarded_at'] ?? 0) >= $validAfter));
        $byCode = [];
        foreach ($this->receipts as $receipt) {
            $byCode[$receipt['code'] ?? ''][] = $receipt;
        }
        $this->byCode = $byCode;
        $credits = [];
        $pairs = [];
        foreach (self::CERTIFICATES as $title => $certificate) {
            $credits[$title] = $this->certificates($certificate);
            $unconverted = [];
            foreach ($this->certificates('R_'.$certificate) as $reserve) {
                if (in_array($title, $reserve['details']['winner_championships'] ?? [], true)) {
                    $credits[$title][] = $reserve;
                } elseif (count($unconverted) < 2) {
                    $unconverted[] = $reserve;
                }
            }
            if (isset($unconverted[1])) {
                $pairs[$title] = [$unconverted[0], $unconverted[1]];
                $credits[$title][] = $unconverted[1];
            }
        }
        $this->credits = $credits;
        $this->reservePairs = $pairs;
    }

    /** @param array<string,mixed> $balance */
    public static function validAfter(array $balance, int $at): int
    {
        return $at - ($balance['regulations']['certificate_validity_months'] ?? 60) * PetAgeRules::SECONDS_PER_MONTH;
    }

    /** @param array<string,mixed> $profile */
    public static function meetsWorkingRequirement(array $profile, bool $adult): bool
    {
        return ! $adult || ! ($profile['working_breed'] ?? false) || ($profile['working_certificate'] ?? false);
    }

    /** @return list<array<string,mixed>> */
    public function certificates(string $code): array
    {
        return $this->byCode[$code] ?? [];
    }

    public function specialtyCount(string $code): int
    {
        return count(array_filter($this->certificates($code), fn (array $receipt): bool => ($receipt['rank'] ?? '') === 'specialty'));
    }

    /** @return list<array<string,mixed>> */
    public function credits(string $title): array
    {
        return $this->credits[$title];
    }

    /** @return list<array<string,mixed>> */
    public function specialCredits(): array
    {
        return array_values(array_filter($this->credits('CH_RUS'), fn (array $receipt): bool => in_array($receipt['rank'] ?? '', self::SPECIAL_RANKS, true)));
    }

    /**
     * @param  list<array<string,mixed>>  $credits
     * @return list<array<string,mixed>>
     */
    public function sources(string $title, array $credits): array
    {
        $pair = $this->reservePairs[$title] ?? null;
        if ($pair !== null && in_array($pair[1]['title_id'], array_column($credits, 'title_id'), true)) {
            $credits[] = $pair[0];
        }

        return $credits;
    }
}
