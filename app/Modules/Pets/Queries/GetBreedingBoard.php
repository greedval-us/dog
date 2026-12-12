<?php

namespace App\Modules\Pets\Queries;

use App\Models\BreedingListing;
use App\Models\BreedingPartner;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\BreedingGeneticsCalculator;
use App\Modules\Pets\Calculators\BreedingRules;
use App\Modules\Pets\Calculators\ListingPriceRules;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\DTO\PetStatSnapshot;
use App\Modules\Pets\DTO\PetTitleData;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Pets\Enums\PetStat;
use App\Modules\Players\Calculators\PlayerLevelRules;
use App\Modules\Players\Enums\PlayerStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final class GetBreedingBoard
{
    public function __construct(
        private PrepareBreedingBoard $preparation,
        private BreedingEligibility $eligibility,
        private BreedingGeneticsCalculator $genetics,
        private GetInheritedCoatWeights $coatWeights,
    ) {}

    /** @return array<string,mixed> */
    public function handle(User $user, string $locale, ?int $petId = null, ?string $kind = null, ?int $partnerId = null): array
    {
        $at = CarbonImmutable::now()->startOfSecond();
        $level = PlayerLevelRules::progress($user->experience)['level'];
        $minimumLevel = config('doglive.breeding_minimum_level');
        $candidates = $this->preparation->handle($user, $at, $petId, $kind, $partnerId);
        $selected = $candidates->selected;
        $chosen = $candidates->chosen;
        $ownPair = $chosen !== null && $chosen->pet->user_id === $user->id;
        $card = fn (Pet $pet): array => $this->parent($pet, $locale, $candidates->parentReasons[$pet->id] ?? null);
        $preview = $selected !== null && $chosen !== null
            ? $this->preview($selected, $chosen->pet, $locale, $candidates->parentReasons, $ownPair)
            : null;

        return [
            'serverNow' => now()->toIso8601String(),
            'cooldownSeconds' => config('doglive.breeding_cooldown_seconds'),
            'pregnancySeconds' => config('doglive.breeding_birth_seconds'),
            'puppyDecisionDays' => config('doglive.puppy_decision_days'),
            'listingPrice' => ListingPriceRules::withDefault((int) config('doglive.breeding_listing_default_price')),
            'breedingMinimumMonths' => PetAgeRules::BREEDING_MINIMUM_MONTHS,
            'breedingMaximumMonths' => PetAgeRules::BREEDING_MAXIMUM_MONTHS,
            'breedingRules' => [
                'minLitterSize' => BreedingRules::MIN_LITTER_SIZE,
                'maxLitterSize' => BreedingRules::MAX_LITTER_SIZE,
                'startingPercent' => PetStat::INITIAL_PERCENT,
                'coatGenerations' => BreedingPedigree::COAT_GENERATIONS,
                'trainingThresholds' => BreedingRules::trainingThresholds(),
                'neutralPercent' => BreedingRules::NEUTRAL_TRAINING_PERCENT,
                'minBonusPercent' => BreedingRules::MIN_STEP_BONUS_PERCENT,
                'maxBonusPercent' => BreedingRules::MAX_STEP_BONUS_PERCENT,
                'maxPenaltyPercent' => BreedingRules::MAX_TRAINING_PENALTY_PERCENT,
                'variationPercent' => BreedingRules::OFFSPRING_VARIATION_PERCENT,
            ],
            'access' => ['level' => $level, 'requiredLevel' => $minimumLevel, 'allowed' => $level >= $minimumLevel && $user->status === PlayerStatus::Active],
            'dogs' => $candidates->dogs->map($card)->all(),
            'ownListings' => $candidates->ownListings->map(fn (BreedingListing $listing): array => ['id' => $listing->id, 'petId' => $listing->pet_id, 'price' => $listing->price, 'isActive' => $listing->is_active])->all(),
            'listingPagination' => $candidates->listingPagination,
            'listings' => $candidates->listings->map(function (BreedingListing $listing) use ($card): array {
                $owner = $listing->user ?? throw new LogicException('A visible breeding listing requires an owner.');

                return [
                    'id' => $listing->id, 'price' => $listing->price,
                    'owner' => ['username' => $owner->username], 'pet' => $card($listing->pet),
                ];
            })->values()->all(),
            'partners' => $candidates->partners->map(fn (BreedingPartner $partner): array => ['id' => $partner->id, 'price' => $partner->price, 'pet' => $card($partner->pet)])->all(),
            'selection' => ['petId' => $selected?->id, 'kind' => $chosen === null ? null : $kind, 'partnerId' => $chosen?->id],
            'ownPair' => $ownPair,
            'selectedPrice' => $chosen === null || $ownPair ? 0 : $chosen->price,
            'preview' => $preview, 'operationToken' => (string) Str::uuid(),
        ];
    }

    /**
     * @param  array<int, string|null>  $parentReasons
     * @return array<string,mixed>
     */
    private function preview(Pet $selected, Pet $other, string $locale, array $parentReasons, bool $ownPair): array
    {
        $pedigree = new BreedingPedigree;
        $reason = $parentReasons[$selected->id] ?? $parentReasons[$other->id] ?? null;
        if ($selected->dog_id !== $other->dog_id || $selected->sex === $other->sex || ! $selected->is_purebred || ! $other->is_purebred) {
            $reason = 'breeding.errors.incompatible';
        } elseif ($this->eligibility->related($selected, $other, $pedigree)) {
            $reason = 'breeding.errors.related';
        }

        $father = $selected->sex === PetSex::Male ? $selected : $other;
        $mother = $selected->sex === PetSex::Female ? $selected : $other;
        $ranges = [];
        foreach (PetStat::cases() as $stat) {
            $first = $this->genetics->range((int) $father->getAttribute($stat->value), (int) $father->getAttribute($stat->potentialColumn()));
            $second = $this->genetics->range((int) $mother->getAttribute($stat->value), (int) $mother->getAttribute($stat->potentialColumn()));
            $ranges[] = [
                'stat' => $stat->value,
                'min' => $this->genetics->offspringPotential($first['min'], $second['min'], BreedingGeneticsCalculator::MIN_OFFSPRING_SPREAD),
                'max' => $this->genetics->offspringPotential($first['max'], $second['max'], BreedingGeneticsCalculator::MAX_OFFSPRING_SPREAD),
            ];
        }

        $weights = $this->coatWeights->handle($father, $mother, $pedigree);
        $total = array_sum($weights);
        $colors = [];
        foreach ($weights as $code => $weight) {
            $colors[] = ['code' => $code, 'label' => $selected->dog->coat_colors[$code][$locale] ?? $code, 'chance' => $weight / $total * 100, 'rare' => in_array($code, $selected->dog->rareCoatColors(), true)];
        }
        if ($colors === []) {
            $reason = 'breeding.errors.unavailable';
        }

        return [
            'father' => $this->parent($father, $locale, $parentReasons[$father->id] ?? null),
            'mother' => $this->parent($mother, $locale, $parentReasons[$mother->id] ?? null),
            'ranges' => $ranges, 'colors' => $colors, 'reason' => $reason, 'ownPair' => $ownPair,
        ];
    }

    /** @return array<string,mixed> */
    private function parent(Pet $pet, string $locale, ?string $reason): array
    {
        return [
            'id' => $pet->id, 'name' => $pet->name, 'sex' => $pet->sex->value,
            'breed' => $pet->dog->breed, 'breedName' => $pet->dog->localizedName($locale),
            'coatColor' => $pet->coat_color, 'coatColorLabel' => $pet->dog->coat_colors[$pet->coat_color][$locale] ?? $pet->coat_color,
            'generation' => $pet->generation, 'stats' => PetStatSnapshot::fromPet($pet)->withPotentials(),
            'exterior' => $pet->exterior, 'titles' => PetTitleData::fromPet($pet, $locale),
            'reason' => $reason, 'cooldownUntil' => $pet->breeding_available_at?->toIso8601String(),
        ];
    }
}
