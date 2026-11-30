<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;
use Illuminate\Database\Eloquent\Collection;

final class RegulatedEventSettlement
{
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
        $groupRing = EventRegulationData::isGroupRing($event);
        foreach ($entries as $entry) {
            $entry->result = $calculation->results[$entry->id];
            $entry->rank = $calculation->ranks[$entry->id];
        }
        foreach ($calculation->awards as $award) {
            $entry = $entries->get($award['entry_id']);
            if ($entry === null || $entry->is_npc || ! $pets->has($entry->pet_id)) {
                continue;
            }
            $this->titles->record($event, $entry, $pets->get($entry->pet_id), $award);
        }
        $winners = [];
        foreach ($entries as $entry) {
            $owner = $owners->get($entry->user_id);
            $pet = $pets->get($entry->pet_id);
            $entry->status = 'completed';
            $entry->completed_at = $event->ends_at;
            $entry->prize = ! $entry->is_npc && $owner !== null && $entry->rank !== null
                ? ($event->rules['prizes'][$entry->rank - 1] ?? 0) : 0;
            $entry->save();
            if (! $entry->is_npc && $groupRing) {
                foreach (EventRegulationData::memberIds($event, $entry->plan, $entry->pet_id) as $id) {
                    $member = $pets->get($id);
                    if ($member !== null && $member->activity_token === $entry->operation_token) {
                        $member->clearActivity();
                        $member->last_activity_at = $event->ends_at;
                        $member->save();
                    }
                }
            }
            $won = $entry->rank === 1 && ($entry->result['qualified'] ?? false);
            $memberCareer = in_array($event->discipline, ['couple', 'breeders'], true) && $groupRing;
            if (! $entry->is_npc && $memberCareer) {
                foreach ($entry->snapshot['members'] as $savedMember) {
                    $member = $pets->get($savedMember['id']);
                    if ($member !== null) {
                        $this->career->record($event, $entry, $member);
                        if ($won) {
                            $winners[] = $member->id;
                        }
                    }
                }
            }
            if ($entry->is_npc || $owner === null || $pet === null) {
                continue;
            }
            if ($entry->prize > 0) {
                $this->wallet->change($owner, 'coins', $entry->prize, 'event-entry:'.$entry->id.':prize', 'event_prize');
            }
            if (! $memberCareer) {
                $this->career->record($event, $entry, $pet);
                if ($won) {
                    $winners[] = $pet->id;
                }
            }
            $show = GameEventDiscipline::from($event->discipline)->isExhibition();
            $this->progress->award($owner, $entry, fn (GameEventEntry $completed): PlayerProgressFact => new PlayerProgressFact(
                $show ? 'exhibition' : 'competition', $completed->completed_at,
                competitionWin: $won && ! $show, exhibitionWin: $won && $show,
            ), onlyAffectedAchievements: true);
            if ($pet->activity_token === $entry->operation_token) {
                $pet->clearActivity();
                $pet->last_activity_at = $event->ends_at;
                $pet->save();
            }
        }

        return $winners;
    }
}
