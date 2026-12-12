<?php

namespace App\Modules\Pets\Queries;

use App\Models\BreedingLitter;
use App\Models\Puppy;
use App\Models\User;
use App\Modules\Pets\DTO\PuppyCardData;
use App\Modules\Pets\Enums\PuppyStatus;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * @phpstan-import-type Card from PuppyCardData
 * @phpstan-import-type ParentTitles from GetPuppyParentTitles
 */
final class GetPlayerPuppies
{
    public function __construct(private GetPuppyParentTitles $parentTitles) {}

    /** @return array{serverNow: string, puppyDecisionDays:int, puppies: list<Card>, parentTitles: ParentTitles, pregnancies: list<array{id: int, fatherName: string, motherName: string, dueAt: string}>, pagination: array{nextCursor: string|null, previousCursor: string|null}} */
    public function handle(User $user, string $locale, ?int $parentId = null, int $perPage = 12): array
    {
        if ($perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('Page size must be between 1 and 100.');
        }
        $at = now();
        $query = Puppy::query()->where('user_id', $user->id)->whereIn('status', PuppyStatus::AWAITING_DECISION)
            ->where('expires_at', '>', $at)->with(['dog', 'litter:id,born_at', 'user:id,name,username']);
        $pregnancies = BreedingLitter::query()->whereNull('delivered_at')->whereHas('puppies',
            fn (Builder $puppies): Builder => $puppies->where('user_id', $user->id)->where('status', PuppyStatus::Unborn)
        )->with(['father:id,name', 'mother:id,name']);
        if ($parentId !== null) {
            $query->where(fn (Builder $puppies): Builder => $puppies->where('father_id', $parentId)->orWhere('mother_id', $parentId));
            $pregnancies->where(fn (Builder $litters): Builder => $litters->where('father_id', $parentId)->orWhere('mother_id', $parentId));
        }
        $page = $query->orderBy('id')->cursorPaginate($perPage);

        return [
            'serverNow' => $at->toIso8601String(),
            'puppyDecisionDays' => config('doglive.puppy_decision_days'),
            'puppies' => array_values($page->getCollection()->map(fn (Puppy $puppy): array => PuppyCardData::fromModel($puppy, $locale, $at))->all()),
            'parentTitles' => $this->parentTitles->handle($page->items(), $locale),
            'pregnancies' => array_values($pregnancies->orderBy('born_at')->orderBy('id')->get()->map(fn (BreedingLitter $litter): array => [
                'id' => $litter->id, 'fatherName' => $litter->father->name, 'motherName' => $litter->mother->name,
                'dueAt' => $litter->born_at->toIso8601String(),
            ])->all()),
            'pagination' => ['nextCursor' => $page->nextCursor()?->encode(), 'previousCursor' => $page->previousCursor()?->encode()],
        ];
    }
}
