<?php

namespace App\Modules\Pets\Queries;

use App\Models\PetSaleListing;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\DTO\PetSaleData;
use App\Modules\Pets\Enums\PetSex;
use App\Modules\Players\Enums\PlayerStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;

/** @phpstan-import-type Card from PetSaleData */
final class GetPetMarket
{
    public const PAGE_SIZE = 12;

    private const CARD_RELATIONS = ['pet.dog', 'pet.titles', 'user:id,username'];

    public function __construct(private PetDecayCalculator $decay, private PetOwnershipEligibility $eligibility) {}

    /** @return array{listings:list<Card>, ownListings:list<Card>, pagination:array{nextCursor:string|null,previousCursor:string|null}} */
    public function handle(User $viewer, string $locale, ?Cursor $cursor = null, ?PetSex $sex = null): array
    {
        $at = CarbonImmutable::now();
        $query = $this->baseQuery($viewer, $sex);
        $public = (clone $query)->where('user_id', '!=', $viewer->id);
        $cursor ??= CursorPaginator::resolveCurrentCursor();
        $page = $this->visiblePage($public, $cursor, $at);
        if ($cursor !== null && $page->isEmpty()) {
            $page = $this->visiblePage($public, null, $at);
        }
        $own = $query->where('user_id', $viewer->id)->orderBy('id')->get()
            ->filter(fn (PetSaleListing $listing): bool => $this->isVisible($listing, $at));
        (new Collection([...$page->items(), ...$own]))->loadMissing(self::CARD_RELATIONS);
        $card = fn (PetSaleListing $listing): array => PetSaleData::fromModel($listing, $locale);

        return [
            'listings' => array_values($page->getCollection()->map($card)->all()),
            'ownListings' => array_values($own->map($card)->all()),
            'pagination' => ['nextCursor' => $page->nextCursor()?->encode(), 'previousCursor' => $page->previousCursor()?->encode()],
        ];
    }

    /** @return Card */
    public function find(User $viewer, int $listingId, string $locale): array
    {
        $listing = $this->baseQuery($viewer)->findOrFail($listingId);
        if (! $this->isVisible($listing, CarbonImmutable::now())) {
            throw (new ModelNotFoundException)->setModel(PetSaleListing::class, [$listingId]);
        }

        return PetSaleData::fromModel($listing->loadMissing(self::CARD_RELATIONS), $locale);
    }

    /**
     * Project candidates before counting the page and the extra row that determines its next cursor.
     *
     * @param  Builder<PetSaleListing>  $query
     * @return CursorPaginator<int, PetSaleListing>
     */
    private function visiblePage(Builder $query, ?Cursor $cursor, CarbonImmutable $at): CursorPaginator
    {
        $backwards = $cursor?->pointsToPreviousItems() ?? false;
        if ($cursor !== null) {
            $query = (clone $query)->where('id', $backwards ? '<' : '>', $cursor->parameter('id'));
        }
        $size = self::PAGE_SIZE + 1;
        $candidates = $backwards ? $query->lazyByIdDesc($size) : $query->lazyById($size);
        $visible = $candidates->filter(fn (PetSaleListing $listing): bool => $this->isVisible($listing, $at))->take($size);

        return new CursorPaginator($visible->all(), self::PAGE_SIZE, $cursor, ['parameters' => ['id']]);
    }

    /** @return Builder<PetSaleListing> */
    private function baseQuery(User $viewer, ?PetSex $sex = null): Builder
    {
        return PetSaleListing::query()->with('pet')
            ->where('is_active', true)
            ->whereHas('user', fn (Builder $query): Builder => $query->where('status', PlayerStatus::Active))
            ->whereHas('pet', function (Builder $pets) use ($viewer, $sex): void {
                $pets->whereColumn('pets.user_id', 'pet_sale_listings.user_id')
                    ->when($sex !== null, fn (Builder $query): Builder => $query->where('sex', $sex))
                    ->where(function (Builder $visible) use ($viewer): void {
                        $visible->where(fn (Builder $own) => $own->where('user_id', $viewer->id)->active())
                            ->orWhere($this->eligibility->restrictToTransferable(...));
                    });
            });
    }

    private function isVisible(PetSaleListing $listing, CarbonImmutable $at): bool
    {
        $listing->pet->advanceTo($at, $this->decay);

        return $listing->pet->isActive() && $listing->pet->user_id === $listing->user_id;
    }
}
