<?php

namespace App\Modules\Pets\DTO;

use App\Models\BreedingListing;
use App\Models\BreedingPartner;
use App\Models\Pet;
use Illuminate\Support\Collection;

final readonly class BreedingBoardCandidates
{
    /**
     * @param  Collection<int, Pet>  $dogs
     * @param  Collection<int, BreedingListing>  $listings
     * @param  Collection<int, BreedingListing>  $ownListings
     * @param  Collection<int, BreedingPartner>  $partners
     * @param  array{nextCursor: ?string, previousCursor: ?string}  $listingPagination
     * @param  array<int, string|null>  $parentReasons
     */
    public function __construct(
        public Collection $dogs,
        public Collection $listings,
        public Collection $ownListings,
        public Collection $partners,
        public array $listingPagination,
        public ?Pet $selected,
        public BreedingListing|BreedingPartner|null $chosen,
        public array $parentReasons,
    ) {}
}
