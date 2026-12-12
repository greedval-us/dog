<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\Enums\ExhibitionClass;

final class ExhibitionEntryRules
{
    private const int PROGENY_MINIMUM_MONTHS = 15;

    private const int FCI_GROUP_MINIMUM_MONTHS = 3;

    private const int RKF_GROUP_MINIMUM_MONTHS = 9;

    /** @param array<string,mixed> $rules */
    public function __construct(private readonly array $rules = []) {}

    /**
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public function validPlanFields(string $discipline, array $profile, array $plan): bool
    {
        $fields = match ($discipline) {
            'conformation' => ['stages', 'exhibition_class'],
            'progeny' => ['stages', 'offspring_ids'],
            'couple', 'breeders' => ['stages', 'member_ids'],
            default => [],
        };
        if ($fields === [] || array_diff(array_keys($plan), $fields) !== []) {
            return false;
        }
        if ($discipline === 'conformation') {
            return is_string($plan['exhibition_class'] ?? null);
        }
        $progeny = $discipline === 'progeny';
        $ids = $plan[$progeny ? 'offspring_ids' : 'member_ids'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids)) {
            return false;
        }
        $validCount = $progeny
            ? $this->allowsOffspringCount(count($ids))
            : ShowGroupRules::allowsMemberCount($discipline, count($ids) + 1);
        if (! $validCount || count(array_filter($ids, static fn (mixed $id): bool => is_int($id) && $id > 0)) !== count($ids)
            || count(array_unique($ids)) !== count($ids)) {
            return false;
        }

        return $progeny || (! in_array($profile['id'] ?? null, $ids, true) && ($plan['stages'] ?? []) === array_fill(0, 3, 'balanced'));
    }

    /** @return array{min:int,max:int} */
    public function offspringLimits(): array
    {
        return ['min' => $this->rules['progeny_minimum'], 'max' => $this->rules['progeny_maximum']];
    }

    public function allowsOffspringCount(int $count): bool
    {
        $limits = $this->offspringLimits();

        return $count >= $limits['min'] && $count <= $limits['max'];
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $plan
     */
    public function minimumMonths(string $discipline, array $regulation, array $plan): int
    {
        return match ($discipline) {
            'conformation' => ($plan['exhibition_class'] ?? '') === '' ? ExhibitionClass::MINIMUM_MONTHS
                : (ExhibitionClass::tryFrom($plan['exhibition_class']) ?? ExhibitionClass::Open)->minimumMonths(),
            'progeny' => self::PROGENY_MINIMUM_MONTHS,
            'couple', 'breeders' => ($regulation['system'] ?? 'rkf') === 'fci' ? self::FCI_GROUP_MINIMUM_MONTHS : self::RKF_GROUP_MINIMUM_MONTHS,
            default => PHP_INT_MAX,
        };
    }

    /**
     * @param  array<string,mixed>  $regulation
     * @param  array<string,mixed>  $profile
     * @param  array<string,mixed>  $plan
     */
    public static function ineligibility(string $discipline, array $regulation, array $profile, int $ageMonths, array $plan): ?string
    {
        $reason = 'events.regulations.unavailable.';
        $recognized = $profile[($regulation['system'] ?? 'rkf') === 'fci' ? 'recognized_fci' : 'recognized_rkf'] ?? false;
        if (! $recognized || ! ($profile['registered'] ?? false)) {
            return $reason.'registry';
        }
        if (isset($regulation['breedId']) && $regulation['breedId'] !== ($profile['breed_id'] ?? null)) {
            return $reason.'breed';
        }
        if ($discipline !== 'conformation') {
            return null;
        }
        $class = ExhibitionClass::tryFrom($plan['exhibition_class'] ?? '');
        if ($class === null || ! $class->includes($ageMonths)) {
            return $reason.'age';
        }
        if ($class === ExhibitionClass::Working && (! ($profile['working_breed'] ?? false) || ! ($profile['working_certificate'] ?? false))) {
            return $reason.'working_certificate';
        }
        if ($class === ExhibitionClass::Champion && array_intersect($profile['championships'] ?? [], ['CH_RUS', 'CIB', 'CIE']) === []) {
            return $reason.'champion';
        }
        if ($class === ExhibitionClass::ClubChampion && (($regulation['rank'] ?? '') !== 'specialty' || ! in_array('CH_CLUB', $profile['championships'] ?? [], true))) {
            return $reason.'champion';
        }

        return null;
    }
}
