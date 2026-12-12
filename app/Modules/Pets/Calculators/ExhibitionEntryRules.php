<?php

namespace App\Modules\Pets\Calculators;

use App\Modules\Pets\Enums\ExhibitionClass;

final class ExhibitionEntryRules
{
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
