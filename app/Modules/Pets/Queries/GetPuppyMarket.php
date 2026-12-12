<?php

namespace App\Modules\Pets\Queries;

use App\Models\Puppy;
use App\Modules\Pets\Calculators\PetAgeRules;
use App\Modules\Pets\DTO\PuppyCardData;
use App\Modules\Pets\Enums\PuppyStatus;
use App\Modules\Players\Enums\PlayerStatus;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * @phpstan-import-type Card from PuppyCardData
 * @phpstan-import-type ParentTitles from GetPuppyParentTitles
 */
final class GetPuppyMarket
{
    public function __construct(private GetPuppyParentTitles $parentTitles) {}

    /** @return array{serverNow: string, puppies: list<Card>, parentTitles: ParentTitles, pagination: array{nextCursor: string|null, previousCursor: string|null}} */
    public function handle(string $locale, string $source = 'players', int $perPage = 12): array
    {
        if (! in_array($source, ['players', 'kennel'], true) || $perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('Invalid puppy market filter.');
        }
        $at = now();
        $query = Puppy::query()->with(['dog', 'litter:id,born_at', 'user:id,name,username'])
            ->where('status', $source === 'kennel' ? PuppyStatus::Kennel : PuppyStatus::Listed)
            ->whereHas('litter', fn (Builder $litter): Builder => $litter->where('born_at', '>', $at->subSeconds(PetAgeRules::MINIMUM_LIFESPAN_SECONDS)));
        if ($source === 'players') {
            $query->where('expires_at', '>', $at)->whereHas('user', fn (Builder $owner): Builder => $owner->where('status', PlayerStatus::Active));
        }
        $page = $query->orderBy('id')->cursorPaginate($perPage);

        return [
            'serverNow' => $at->toIso8601String(),
            'puppies' => array_values($page->getCollection()->map(fn (Puppy $puppy): array => PuppyCardData::fromModel($puppy, $locale, $at))->all()),
            'parentTitles' => $this->parentTitles->handle($page->items(), $locale),
            'pagination' => ['nextCursor' => $page->nextCursor()?->encode(), 'previousCursor' => $page->previousCursor()?->encode()],
        ];
    }
}
