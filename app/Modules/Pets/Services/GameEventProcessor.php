<?php

namespace App\Modules\Pets\Services;

use App\Models\BreedingLitter;
use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\Enums\PetBoardingPlan;
use App\Modules\Pets\Queries\GetPendingEventRegistrations;
use App\Modules\Pets\Queries\GetShowGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class GameEventProcessor
{
    public function __construct(private GameEventFreezing $freezing, private GameEventSettlement $settlement, private GetPendingEventRegistrations $registrations, private PetBoarding $boarding, private GetShowGroup $groups) {}

    public function processDue(?CarbonImmutable $at = null, ?User $owner = null, ?int $limit = null): int
    {
        $at = ($at ?? CarbonImmutable::now())->startOfSecond();
        $limit ??= (int) config('game-events.processing.background_batch_size', 100);
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Event processing batch size must be between 1 and 1000.');
        }
        $count = 0;
        foreach ($this->dueEvents($at, $owner)->select('id')->orderBy('starts_at')->orderBy('id')->limit($limit)->get() as $event) {
            $count += $this->process($event->id, $at) ? 1 : 0;
        }

        return $count;
    }

    public function processForOwner(User $user, ?CarbonImmutable $at = null): int
    {
        return $this->processDue($at, $user);
    }

    public function hasDueRegistrations(User $owner, ?CarbonImmutable $at = null): bool
    {
        return $this->registrations->handle($owner, $at ?? CarbonImmutable::now());
    }

    public function hasDueEvents(?CarbonImmutable $at = null, ?User $owner = null): bool
    {
        return $this->dueEvents($at ?? CarbonImmutable::now(), $owner)->exists();
    }

    /** @return Builder<GameEvent> */
    private function dueEvents(CarbonImmutable $at, ?User $owner): Builder
    {
        $query = GameEvent::query()->where(fn (Builder $query) => $query
            ->where(fn (Builder $registration) => $registration->where('status', 'registration')->where('closes_at', '<=', $at)
                ->where(fn (Builder $ready) => $ready->whereNull('rules->group_freezes_at')->orWhere('rules->group_freezes_at', '<=', $at->utc()->toIso8601String())))
            ->orWhere(fn (Builder $frozen) => $frozen->where('status', 'frozen')->where('ends_at', '<=', $at)));
        if ($owner !== null) {
            $petIds = array_values($owner->pets()->get(['id'])->map(static fn (Pet $pet): int => $pet->id)->all());
            $query->whereHas('entries', fn (Builder $entries) => $entries->where(fn (Builder $participants) => $participants->where('user_id', $owner->id)
                ->orWhere(fn (Builder $members) => $members->involvingPets($petIds)))->whereIn('status', ['registered', 'frozen']));
        }

        return $query;
    }

    private function process(int $eventId, CarbonImmutable $at): bool
    {
        $thresholds = [];

        return DB::transaction(function () use ($eventId, $at, &$thresholds): bool {
            $event = GameEvent::query()->lockForUpdate()->findOrFail($eventId);
            if (! in_array($event->status, ['registration', 'frozen'], true)
                || ($event->status === 'registration' && $event->closes_at->isAfter($at))
                || ($event->status === 'frozen' && $event->ends_at->isAfter($at))) {
                return false;
            }
            $entries = $event->entries()->whereIn('status', ['registered', 'frozen'])->orderBy('id')->get();
            if (EventRegulationData::isGroupRing($event) && $event->status === 'registration') {
                $source = $this->groups->source($event);
                if ($source !== null && (! in_array($source->status, ['settled', 'cancelled'], true) || $this->groups->freezeAt($event)->isAfter($at))) {
                    return false;
                }
            }
            $memberIds = $entries->pluck('pet_id')->filter();
            if (EventRegulationData::isGroupRing($event)) {
                $memberIds = $entries->where('is_npc', false)
                    ->flatMap(static fn ($entry): array => EventRegulationData::memberIds($event, $entry->plan, $entry->pet_id))->unique();
            }
            $ownerIds = $entries->pluck('user_id')->filter();
            if (EventRegulationData::isGroupRing($event)) {
                $ownerIds = $ownerIds->merge(Pet::query()->whereIn('id', $memberIds)->pluck('user_id'))->unique();
            }
            $ownerIds = $ownerIds->filter()->unique();
            if ($at->greaterThanOrEqualTo($event->ends_at)) {
                $breeders = BreedingLitter::query()->whereNotNull('initiator_id')->whereNotNull('delivered_at')
                    ->whereHas('puppies', fn (Builder $puppies): Builder => $puppies->whereIn('pet_id', $entries->pluck('pet_id')->filter()))
                    ->distinct()->pluck('initiator_id');
                $ownerIds = $ownerIds->merge($breeders);
            }
            $owners = User::query()->whereIn('id', $ownerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $boardingOwners = $owners->only($ownerIds->all())
                ->filter(fn (User $owner): bool => $owner->boarding_plan !== PetBoardingPlan::Off);
            $pets = Pet::query()->where(fn (Builder $query) => $query->whereIn('id', $memberIds)
                ->orWhere(fn (Builder $boardingPets) => $boardingPets->whereIn('user_id', $boardingOwners->keys())
                    ->active()))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($event->status === 'registration') {
                $this->coverBoardingOwners($boardingOwners, $pets, EventRegulationData::isGroupRing($event) ? $this->groups->freezeAt($event) : $event->closes_at, $thresholds);
                $this->freezing->freeze($event, $entries, $owners, $pets, $at, $thresholds);
            }
            if ($event->status === 'frozen' && $at->greaterThanOrEqualTo($event->ends_at)) {
                $this->coverBoardingOwners($boardingOwners, $pets, $event->ends_at, $thresholds);
                $this->settlement->settle($event, $owners, $pets, $at);
            }

            return true;
        }, attempts: 3);
    }

    /** @param Collection<int, User> $owners
     * @param  Collection<int, Pet>  $pets
     * @param  array<string, int>  $thresholds
     */
    private function coverBoardingOwners(Collection $owners, Collection $pets, CarbonImmutable $at, array &$thresholds): void
    {
        foreach ($owners as $owner) {
            $this->boarding->cover($owner, $pets->filter(fn (Pet $pet): bool => $pet->user_id === $owner->id && $pet->archivedAt() === null), $at, $thresholds);
        }
    }
}
