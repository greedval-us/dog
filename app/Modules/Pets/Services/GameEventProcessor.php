<?php

namespace App\Modules\Pets\Services;

use App\Models\BreedingLitter;
use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\PreparedRegulatedEvent;
use App\Modules\Pets\Enums\PetBoardingPlan;
use App\Modules\Pets\Queries\GetPendingEventRegistrations;
use App\Modules\Pets\Queries\GetShowGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class GameEventProcessor
{
    public function __construct(private GameEventFreezing $freezing, private GameEventSettlement $settlement, private GetPendingEventRegistrations $registrations, private PetBoarding $boarding, private GetShowGroup $groups, private RegulatedEventPreparation $preparation) {}

    public function processDue(?CarbonImmutable $at = null, ?User $owner = null, ?int $limit = null): int
    {
        $at = ($at ?? CarbonImmutable::now())->startOfSecond();

        return $this->processBatch($this->dueBatch($at, $owner, $limit), $at);
    }

    /** @return Collection<int, GameEvent> */
    private function dueBatch(CarbonImmutable $at, ?User $owner = null, ?int $limit = null): Collection
    {
        $limit ??= (int) config('game-events.processing.background_batch_size', 100);
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Event processing batch size must be between 1 and 1000.');
        }

        return $this->dueEvents($at, $owner)->orderBy('starts_at')->orderBy('id')->limit($limit)->get();
    }

    /** @param Collection<int, GameEvent> $batch */
    private function processBatch(Collection $batch, CarbonImmutable $at): int
    {
        $count = 0;
        foreach ($batch as $event) {
            $count += $this->process($event, $at) ? 1 : 0;
        }

        return $count;
    }

    public function drainDue(CarbonImmutable $at): int
    {
        $at = $at->startOfSecond();
        $processed = 0;
        while (($batch = $this->dueBatch($at))->isNotEmpty()) {
            $count = $this->processBatch($batch, $at);
            if ($count === 0 && $this->dueEvents($at, null)->whereKey($batch->modelKeys())->exists()) {
                throw new RuntimeException('No progress processing due game events: '.implode(', ', $batch->modelKeys()));
            }
            $processed += $count;
        }

        return $processed;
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
            ->where(fn (Builder $registration) => $this->registrations->due($registration, $at))
            ->orWhere(fn (Builder $frozen) => $frozen->where('status', 'frozen')->where('ends_at', '<=', $at)));
        if ($owner !== null) {
            $query->whereHas('entries', fn (Builder $entries) => $entries->involvingOwner($owner->id)->whereIn('status', ['registered', 'frozen']));
        }

        return $query;
    }

    private function process(GameEvent $candidate, CarbonImmutable $at): bool
    {
        $thresholds = [];
        if (DB::transactionLevel() === 0) {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                if ($candidate->status !== 'frozen' || $candidate->ends_at->isAfter($at) || ! EventRegulationData::isRegulated($candidate)) {
                    break;
                }
                $prepared = $this->preparation->prepare($candidate);
                if ($prepared === null) {
                    break;
                }
                $processed = $this->apply($candidate->id, $at, $prepared, $thresholds);
                if ($processed !== null) {
                    return $processed;
                }
                if ($attempt === 0) {
                    $candidate->refresh();
                }
            }
        }

        return $this->apply($candidate->id, $at, null, $thresholds) === true;
    }

    /**
     * Null asks the caller to release the changed snapshot and retry preparation.
     *
     * @param  array<string,int>  $thresholds
     */
    private function apply(int $eventId, CarbonImmutable $at, ?PreparedRegulatedEvent $prepared, array &$thresholds): ?bool
    {
        return DB::transaction(function () use ($eventId, $at, $prepared, &$thresholds): ?bool {
            $event = GameEvent::query()->lockForUpdate()->findOrFail($eventId);
            if (! in_array($event->status, ['registration', 'frozen'], true)
                || ($event->status === 'registration' && $event->closes_at->isAfter($at))
                || ($event->status === 'frozen' && $event->ends_at->isAfter($at))) {
                return false;
            }
            $entries = $event->entries()->whereIn('status', ['registered', 'frozen'])->orderBy('id')->get();
            if ($prepared !== null && ! $this->preparation->matches($prepared, $event, $entries)) {
                return null;
            }
            if (EventRegulationData::isGroupRing($event) && $event->status === 'registration') {
                $source = $this->groups->source($event);
                if ($source !== null && (! in_array($source->status, ['settled', 'cancelled'], true) || $this->groups->freezeAt($event, $source)->isAfter($at))) {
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
            $boardingOwners = $owners->filter(fn (User $owner): bool => $owner->boarding_plan !== PetBoardingPlan::Off);
            $pets = Pet::query()->where(fn (Builder $query) => $query->whereIn('id', $memberIds)
                ->orWhere(fn (Builder $boardingPets) => $boardingPets->whereIn('user_id', $boardingOwners->modelKeys())
                    ->active()))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $frozenEntries = null;
            if ($prepared !== null) {
                // The participant lock wait can overlap an entry edit or an applicant's deletion.
                // Hold the current frozen rows through publication and use this exact roster to apply.
                $frozenEntries = $event->entries()->where('status', 'frozen')->orderBy('id')->lockForUpdate()->get();
                if (! $this->preparation->matches($prepared, $event, $frozenEntries)) {
                    return null;
                }
            }
            if ($event->status === 'registration') {
                $this->coverBoardingOwners($boardingOwners, $pets, EventRegulationData::isGroupRing($event) ? $this->groups->freezeAt($event, $source ?? null) : $event->closes_at, $thresholds);
                $this->freezing->freeze($event, $entries, $owners, $pets, $at, $thresholds);
            }
            if ($event->status === 'frozen' && $at->greaterThanOrEqualTo($event->ends_at)) {
                $this->coverBoardingOwners($boardingOwners, $pets, $event->ends_at, $thresholds);
                $this->settlement->settle($event, $owners, $pets, $at, $prepared?->calculation, $frozenEntries);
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
        if ($owners->isEmpty()) {
            return;
        }
        $byOwner = $pets->filter(fn (Pet $pet): bool => $pet->archivedAt() === null)->groupBy('user_id', preserveKeys: true);
        foreach ($owners as $owner) {
            $this->boarding->cover($owner, $byOwner->get($owner->id) ?? new Collection, $at, $thresholds);
        }
    }
}
