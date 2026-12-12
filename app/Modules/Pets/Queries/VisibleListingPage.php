<?php

namespace App\Modules\Pets\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;

final class VisibleListingPage
{
    public const int PAGE_SIZE = 12;

    /**
     * Project each pet to the current time before counting the page and its extra cursor row.
     *
     * @template TListing of Model
     *
     * @param  Builder<TListing>  $query
     * @param  Closure(TListing): bool  $visible
     * @return CursorPaginator<int, TListing>
     */
    public function handle(Builder $query, Closure $visible, ?Cursor $cursor = null): CursorPaginator
    {
        $cursor ??= CursorPaginator::resolveCurrentCursor();
        if ($cursor !== null) {
            $id = $cursor->toArray()['id'] ?? null;
            if (is_int($id) && $id > 0) {
                $page = $this->page((clone $query)->where('id', $cursor->pointsToPreviousItems() ? '<' : '>', $id), $visible, $cursor);
                if ($page->isNotEmpty()) {
                    return $page;
                }
            }
        }

        return $this->page($query, $visible, null);
    }

    /**
     * @template TListing of Model
     *
     * @param  Builder<TListing>  $query
     * @param  Closure(TListing): bool  $visible
     * @return CursorPaginator<int, TListing>
     */
    private function page(Builder $query, Closure $visible, ?Cursor $cursor): CursorPaginator
    {
        $size = self::PAGE_SIZE + 1;
        $candidates = $cursor?->pointsToPreviousItems() ? $query->lazyByIdDesc($size) : $query->lazyById($size);
        $items = [];
        foreach ($candidates as $listing) {
            if ($visible($listing)) {
                $items[] = $listing;
                if (count($items) === $size) {
                    break;
                }
            }
        }

        return new CursorPaginator($items, self::PAGE_SIZE, $cursor, ['parameters' => ['id']]);
    }
}
