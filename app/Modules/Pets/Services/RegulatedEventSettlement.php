<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

final class RegulatedEventSettlement
{
    private const CAREER_BATCH_SIZE = 100;

    public function __construct(
        private RegulatedEventPreparation $preparation,
        private EventTitleRecorder $titles,
        private RegulatedEventProgress $career,
        private PlayerWallet $wallet,
        private PlayerProgress $progress,
    ) {}

    /**
     * The processor owns the transaction and holds event, owner and pet locks.
     *
     * @param  Collection<int,User>  $owners
     * @param  Collection<int,Pet>  $pets
     * @param  Collection<int,GameEventEntry>|null  $frozenEntries
     * @return list<int>
     */
    public function settle(GameEvent $event, Collection $owners, Collection $pets, ?RegulatedEventCalculation $calculation = null, ?Collection $frozenEntries = null): array
    {
        $entries = ($frozenEntries ?? $event->entries()->where('status', 'frozen')->orderBy('id')->get())->keyBy('id');
        $calculation ??= $this->preparation->calculate($event, $entries);
        foreach ($entries as $entry) {
            $entry->result = $calculation->results[$entry->id];
            $entry->rank = $calculation->ranks[$entry->id];
        }
        $this->titles->recordEventAwards($event, $entries, $pets, $calculation->awards);
        $winners = [];
        foreach ($entries->chunk(self::CAREER_BATCH_SIZE) as $batch) {
            foreach ($this->publishBatch($event, $batch, $owners, $pets) as $petId) {
                $winners[] = $petId;
            }
        }

        return $winners;
    }

    /**
     * Limit career history in memory while publishing the full standings in one transaction.
     *
     * @param  Collection<int,GameEventEntry>  $entries
     * @param  Collection<int,User>  $owners
     * @param  Collection<int,Pet>  $pets
     * @return list<int>
     */
    private function publishBatch(GameEvent $event, Collection $entries, Collection $owners, Collection $pets): array
    {
        $groupRing = $event->isGroupRing();
        $memberCareer = in_array($event->discipline, ['couple', 'breeders'], true) && $groupRing;
        $show = GameEventDiscipline::from($event->discipline)->isExhibition();
        $competitors = $this->competitors($entries, $pets, $memberCareer);
        $prepared = $this->career->prepare($event, $competitors);
        $receipts = [];
        $winners = [];
        foreach ($entries as $entry) {
            $owner = $entry->user_id === null ? null : $owners->get($entry->user_id);
            $entry->status = 'completed';
            $entry->completed_at = $event->ends_at;
            $entry->prize = ! $entry->is_npc && $owner !== null && $entry->rank !== null
                ? ($event->rules['prizes'][$entry->rank - 1] ?? 0) : 0;
            $entry->save();
            if ($entry->is_npc) {
                continue;
            }
            if ($groupRing) {
                foreach ($event->memberIds($entry->plan, $entry->pet_id) as $id) {
                    $member = $pets->get($id);
                    if ($member !== null && $member->activity_token === $entry->operation_token) {
                        $member->clearActivity();
                        $member->last_activity_at = $event->ends_at;
                        $member->save();
                    }
                }
            }
            $won = $entry->rank === 1 && ($entry->result['qualified'] ?? false);
            if ($memberCareer) {
                foreach ($this->frozenMemberIds($entry) as $memberId) {
                    $member = $pets->get($memberId);
                    if ($member !== null) {
                        $this->career->apply($event, $entry, $member, null);
                        if ($won) {
                            $winners[] = $member->id;
                        }
                    }
                }
            }
            $pet = $entry->pet_id === null ? null : $pets->get($entry->pet_id);
            if ($owner === null || $pet === null) {
                continue;
            }
            if ($entry->prize > 0) {
                $this->wallet->change($owner, 'coins', $entry->prize, 'event-entry:'.$entry->id.':prize', 'event_prize');
            }
            if (! $memberCareer) {
                $this->career->apply($event, $entry, $pet, $prepared[$pet->id] ?? null);
                if ($won) {
                    $winners[] = $pet->id;
                }
            }
            $receipts[] = $entry;
            if ($pet->activity_token === $entry->operation_token) {
                $pet->clearActivity();
                $pet->last_activity_at = $event->ends_at;
                $pet->save();
            }
        }

        $this->career->saveBatch($event, $competitors);
        $this->progress->awardEventEntries($receipts, static function (GameEventEntry $completed) use ($show): PlayerProgressFact {
            $won = $completed->rank === 1 && ($completed->result['qualified'] ?? false);

            return new PlayerProgressFact(
                $show ? 'exhibition' : 'competition', $completed->completed_at,
                competitionWin: $won && ! $show, exhibitionWin: $won && $show,
            );
        });

        return $winners;
    }

    /**
     * @param  Collection<int,GameEventEntry>  $entries
     * @param  Collection<int,Pet>  $pets
     * @return Collection<int,Pet>
     */
    private function competitors(Collection $entries, Collection $pets, bool $memberCareer): Collection
    {
        $competitors = [];
        foreach ($entries as $entry) {
            if ($entry->is_npc) {
                continue;
            }
            $ids = $memberCareer ? $this->frozenMemberIds($entry) : [$entry->pet_id];
            foreach ($ids as $id) {
                if ($id !== null && ($pet = $pets->get($id)) !== null) {
                    $competitors[$pet->id] = $pet;
                }
            }
        }

        return new Collection($competitors);
    }

    /** @return list<int> */
    private function frozenMemberIds(GameEventEntry $entry): array
    {
        $members = $entry->snapshot['members'] ?? null;
        if (! is_array($members) || ! array_is_list($members) || $members === []) {
            throw new LogicException('A frozen group entry must have a list of members in its snapshot.');
        }
        $ids = [];
        foreach ($members as $member) {
            $id = $member['id'] ?? null;
            if (! is_int($id)) {
                throw new LogicException('Every frozen group member must have a pet ID.');
            }
            $ids[] = $id;
        }

        return $ids;
    }
}
