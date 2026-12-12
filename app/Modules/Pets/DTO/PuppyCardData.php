<?php

namespace App\Modules\Pets\DTO;

use App\Models\Puppy;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Enums\PetStat;
use DateTimeInterface;

/**
 * @phpstan-type Card array{id: int, name: string, ageMonths:int, breed: string, breedCode: string, illustration: string|null, sex: string, coatColor: string, coatLabel: string, generation: int, potentials: array<string, int>, status: string, price: int|null, expiresAt: string, seller: array{id:int, name: string, username: string}|null, exterior: array{type: int, structure: int, movement: int}, fatherId: int, motherId: int}
 */
final readonly class PuppyCardData
{
    /** @return Card */
    public static function fromModel(Puppy $puppy, string $locale, DateTimeInterface $at): array
    {
        $potentials = [];
        foreach (PetStat::cases() as $stat) {
            $potentials[$stat->value] = $puppy->getAttribute($stat->potentialColumn());
        }
        $coat = $puppy->dog->coat_colors[$puppy->coat_color] ?? [];
        $seller = $puppy->user;

        return [
            'id' => $puppy->id,
            'name' => $puppy->name,
            'ageMonths' => (new PetAgeRules)->monthsAt($puppy->litter->born_at, $at),
            'breed' => $puppy->dog->localizedName($locale),
            'breedCode' => $puppy->dog->breed,
            'illustration' => $puppy->dog->illustration(),
            'sex' => $puppy->sex->value,
            'coatColor' => $puppy->coat_color,
            'coatLabel' => $coat[$locale] ?? $coat['en'] ?? $puppy->coat_color,
            'generation' => $puppy->generation,
            'potentials' => $potentials,
            'exterior' => $puppy->exterior,
            'fatherId' => $puppy->father_id,
            'motherId' => $puppy->mother_id,
            'status' => $puppy->status,
            'price' => $puppy->status === 'kennel' ? (int) config('doglive.kennel_price') : $puppy->sale_price,
            'expiresAt' => $puppy->expires_at->toIso8601String(),
            'seller' => $seller === null ? null : ['id' => $seller->id, 'name' => $seller->name, 'username' => $seller->username],
        ];
    }
}
