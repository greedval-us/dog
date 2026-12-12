<?php

namespace App\Modules\Pets\Queries;

use App\Models\BreedingListing;
use App\Models\BreedingPartner;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\DTO\BreedingBoardCandidates;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Players\Calculators\PlayerLevelRules;
use App\Modules\Players\Enums\PlayerStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

final class PrepareBreedingBoard
{
    public function __construct(private BreedingEligibility $eligibility, private PetDecayCalculator $states, private VisibleListingPage $pages) {}

    public function handle(User $user, CarbonImmutable $at, ?int $petId, ?string $kind, ?int $partnerId): BreedingBoardCandidates
    {
        $dogs = $user->pets()->active()->with(['dog', 'titles'])->withExists('activeDiseaseEpisodes')->orderBy('id')->get();
        foreach ($dogs as $dog) {
            $dog->advanceTo($at, $this->states);
        }
        $dogs = $dogs->filter(fn (Pet $dog): bool => $dog->isActive())->values();
        $ownListingPetIds = $dogs->filter(fn (Pet $dog): bool => $this->canKeepListing($dog, $at))->modelKeys();

        $selected = $dogs->firstWhere('id', $petId);
        $listingQuery = $this->activeListingsQuery();
        $partnerQuery = BreedingPartner::query()->where('is_active', true)
            ->with(['pet' => fn (Relation $pets) => $pets->withExists('activeDiseaseEpisodes'), 'pet.dog', 'pet.titles'])->orderBy('id');
        if ($selected !== null) {
            $compatiblePartner = fn (Builder $query) => $query->where('dog_id', $selected->dog_id)->where('sex', '!=', $selected->sex->value);
            $listingQuery->whereHas('pet', $compatiblePartner);
            $partnerQuery->whereHas('pet', $compatiblePartner);
        }

        $listingPage = $this->pages->handle($listingQuery, fn (BreedingListing $listing): bool => $this->listingIsVisible($listing, $at));
        $listings = $listingPage->getCollection()->values();
        if ($kind === 'listing' && $partnerId !== null && ! $listings->contains('id', $partnerId)) {
            $chosenListing = $listingQuery->find($partnerId);
            if ($chosenListing !== null && $this->listingIsVisible($chosenListing, $at)) {
                $listings->push($chosenListing);
            }
        }

        $partners = $partnerQuery->get();
        $parents = $dogs->concat($listings->pluck('pet'))->concat($partners->pluck('pet'));
        $petIds = array_values($parents->filter(fn (Pet $pet): bool => $pet->user_id !== null)
            ->map(fn (Pet $pet): int => $pet->id)->unique()->all());
        $reservedPetIds = $this->reservedPetIds($petIds, $at);
        $parentReasons = [];
        foreach ($parents as $parent) {
            $parentReasons[$parent->id] = $this->eligibility->reason($parent, $at, $parent->user_id === null)
                ?? (isset($reservedPetIds[$parent->id]) ? 'breeding.errors.unavailable' : null);
        }

        $chosen = match ($kind) {
            'listing' => $listings->firstWhere('id', $partnerId),
            'partner' => $partners->firstWhere('id', $partnerId),
            default => null,
        };

        return new BreedingBoardCandidates(
            dogs: $dogs,
            listings: $listings,
            ownListings: BreedingListing::query()->where('user_id', $user->id)->whereIn('pet_id', $ownListingPetIds)->orderBy('id')->get(),
            partners: $partners,
            listingPagination: ['nextCursor' => $listingPage->nextCursor()?->encode(), 'previousCursor' => $listingPage->previousCursor()?->encode()],
            selected: $selected,
            chosen: $chosen,
            parentReasons: $parentReasons,
        );
    }

    /** @return Builder<BreedingListing> */
    private function activeListingsQuery(): Builder
    {
        return BreedingListing::query()->where('is_active', true)
            ->whereHas('user', fn (Builder $query) => $query->where('status', PlayerStatus::Active))
            ->whereHas('pet', fn (Builder $pets) => $pets->active()->whereNull('retired_at')
                ->whereColumn('pets.user_id', 'breeding_listings.user_id'))
            ->with(['user:id,username,experience', 'pet' => fn (Relation $pets) => $pets->withExists('activeDiseaseEpisodes'), 'pet.dog', 'pet.titles']);
    }

    private function listingIsVisible(BreedingListing $listing, CarbonImmutable $at): bool
    {
        if ($listing->user === null || $listing->pet->user_id !== $listing->user_id
            || PlayerLevelRules::progress($listing->user->experience)['level'] < config('doglive.breeding_minimum_level')) {
            return false;
        }
        $listing->pet->advanceTo($at, $this->states);

        return $this->canKeepListing($listing->pet, $at);
    }

    private function canKeepListing(Pet $pet, CarbonImmutable $at): bool
    {
        return $pet->isActive() && $pet->retired_at === null && $pet->ageMonthsAt($at) < PetAgeRules::BREEDING_MAXIMUM_MONTHS;
    }

    /**
     * @param  list<int>  $petIds
     * @return array<int, true>
     */
    private function reservedPetIds(array $petIds, CarbonImmutable $at): array
    {
        if ($petIds === []) {
            return [];
        }

        $entries = GameEventEntry::query()->involvingPets($petIds)->physical()->whereIn('status', ['registered', 'frozen'])
            ->whereHas('event', fn (Builder $events) => $events->whereIn('status', ['registration', 'frozen'])
                ->where('closes_at', '<=', $at->addSecond())->where('ends_at', '>', $at))
            ->with('event:id,discipline,rules')->get(['pet_id', 'plan', 'game_event_id']);
        $reserved = [];
        foreach ($entries as $entry) {
            $members = [$entry->pet_id];
            if (EventRegulationData::isGroupRing($entry->event)) {
                $members = EventRegulationData::memberIds($entry->event, $entry->plan, $entry->pet_id);
            }
            foreach ($members as $id) {
                if (is_int($id) && in_array($id, $petIds, true)) {
                    $reserved[$id] = true;
                }
            }
        }

        return $reserved;
    }
}
