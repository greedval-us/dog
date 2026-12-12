<?php

namespace App\Modules\Pets\Calculators;

/** Version one uses entry IDs and never consumes a regional certificate. */
final readonly class LegacySportChampionships
{
    public function __construct(private ChampionshipProgress $criteria) {}

    /**
     * @param  list<array<string,mixed>>  $history
     * @return array<string,list<array<string,mixed>>>
     */
    public function proofs(string $discipline, array $history): array
    {
        $code = match ($discipline) {
            'agility' => 'CACAg', 'nosework' => 'CACNW', 'canicross' => 'CACT', default => '',
        };
        if ($code === '') {
            return [];
        }
        $byCode = [];
        foreach ($history as $credential) {
            $byCode[$credential['code'] ?? ''][] = $credential;
        }

        $proofs = [];
        $ordinary = $byCode[$code] ?? [];
        $cups = $byCode['SPORT_CUP_RUS'] ?? [];
        $rkf = $byCode['SPORT_CH_RKF'] ?? [];
        $russia = $byCode['SPORT_CH_RUS'] ?? [];
        $regional = $byCode['SPORT_REGIONAL_CH'] ?? [];
        $eligible = $this->criteria->meets([...$cups, ...$rkf], 2, 2) && $cups !== [] && $rkf !== [];
        $eligible = $eligible || $this->criteria->meets($cups, 2, 2) || $this->criteria->meets($rkf, 2, 2);
        $eligible = $eligible || ($cups !== [] && $this->criteria->meets($ordinary, 2, 2) && $this->criteria->meets([...$cups, ...$ordinary], 3, 3));
        $eligible = $eligible || ($rkf !== [] && $this->criteria->meets($ordinary, 2, 2) && $this->criteria->meets([...$rkf, ...$ordinary], 3, 3));
        $eligible = $eligible || ($this->criteria->meets($ordinary, 5, 4) && $this->criteria->distinct($ordinary, 'region') >= 3);
        $eligible = $eligible || (count($regional) >= 2 && $this->criteria->distinct($regional, 'region') >= 2);
        $eligible = $eligible || ($regional !== [] && [...$russia, ...$rkf, ...$cups] !== []);
        if ($eligible) {
            $proofs['SPORT_NATIONAL_CH'] = [...$ordinary, ...$cups, ...$rkf, ...$russia, ...$regional];
        }
        $breed = $byCode[$code.'_BREED'] ?? [];
        if ($this->criteria->meets($breed, 3, 2)) {
            $proofs['SPORT_BREED_CH'] = $breed;
        }
        $regions = [];
        foreach ($byCode['REG_'.$code] ?? [] as $receipt) {
            $regions[$receipt['region'] ?? ''][] = $receipt;
        }
        foreach ($regions as $region => $receipts) {
            if ($region !== '' && $this->criteria->meets($receipts, 3, 2)) {
                $proofs['SPORT_REGIONAL_CH'] = $receipts;
                break;
            }
        }

        return $proofs;
    }
}
