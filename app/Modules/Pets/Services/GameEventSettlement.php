<?php

namespace App\Modules\Pets\Services;

use App\Models\BreedingLitter;
use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Models\Pet;
use App\Models\PetSportRecord;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Calculators\GameEventRandomness;
use App\Modules\Pets\Calculators\GameEventSimulator;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Enums\AchievementMetric;
use App\Modules\Players\Services\PlayerNotifications;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

final class GameEventSettlement
{
    public function __construct(
        private PlayerWallet $wallet,
        private PlayerProgress $progress,
        private GameEventSimulator $simulator,
        private GameEventRandomness $randomness,
        private ExhibitionAwards $exhibitionAwards,
        private RegulatedEventSettlement $regulated,
        private PlayerNotifications $notifications,
    ) {}

    /**
     * The processor owns the transaction and holds event, owner and pet locks.
     *
     * @param  Collection<int, User>  $owners
     * @param  Collection<int, Pet>  $pets
     * @param  Collection<int, GameEventEntry>|null  $frozenEntries  Current locked rows for a validated calculation.
     */
    public function settle(GameEvent $event, Collection $owners, Collection $pets, CarbonImmutable $at, ?RegulatedEventCalculation $calculation = null, ?Collection $frozenEntries = null): void
    {
        $entryIds = $calculation !== null ? array_keys($calculation->results) : array_values($event->entries()->where('status', 'frozen')->get(['id'])
            ->map(static fn (GameEventEntry $entry): int => $entry->id)->all());
        if ($event->isRegulated()) {
            $this->finish($event, $owners, $pets, $this->regulated->settle($event, $owners, $pets, $calculation, $frozenEntries), $at, $entryIds);

            return;
        }
        $winningPetIds = [];
        foreach ($event->entries()->where('status', 'frozen')->orderBy('id')->get()->groupBy('division') as $participants) {
            $results = [];
            $tieBreakers = [];
            foreach ($participants as $entry) {
                $snapshot = $entry->snapshot ?? throw new LogicException('A frozen competition entry must have a snapshot.');
                $results[$entry->id] = $this->simulator->simulate(
                    $event->discipline, $snapshot, $entry->plan, $event->rules,
                    $this->randomness->draws($event->seed.':entry:'.$entry->operation_token, 6),
                );
                $tieBreakers[$entry->id] = hash_hmac('sha256', 'rank:'.$entry->operation_token, $event->seed);
            }
            $ordered = $participants->sort(fn (GameEventEntry $first, GameEventEntry $second): int => $this->simulator->compareResults($event->discipline, $results[$first->id], $results[$second->id], $event->rules['version'])
                ?: strcmp($tieBreakers[$first->id], $tieBreakers[$second->id])
                ?: ($first->id <=> $second->id))->values();
            foreach ($ordered as $index => $entry) {
                $result = $results[$entry->id];
                $entry->result = $result;
                $entry->rank = $index + 1;
                $entry->status = 'completed';
                $entry->completed_at = $event->ends_at;
                $owner = $owners->get($entry->user_id);
                $pet = $pets->get($entry->pet_id);
                $prize = $entry->is_npc || $owner === null || $result['eliminated'] ? 0 : ($event->rules['prizes'][$index] ?? 0);
                $entry->prize = $prize;
                $entry->save();
                if (! $entry->is_npc && $owner !== null && $pet !== null) {
                    if ($prize > 0) {
                        $this->wallet->change($owner, 'coins', $prize, 'event-entry:'.$entry->id.':prize', 'event_prize');
                    }
                    $this->recordCareer($event, $entry, $pet, $result['eliminated']);
                    if ($entry->rank === 1 && ! $result['eliminated']) {
                        $winningPetIds[] = $pet->id;
                    }
                    $this->progress->award($owner, $entry, function (GameEventEntry $completed) use ($event): PlayerProgressFact {
                        $show = GameEventDiscipline::from($event->discipline)->isExhibition();
                        $won = $completed->rank === 1 && ! ($completed->result['eliminated'] ?? true);

                        return new PlayerProgressFact(
                            $show ? 'exhibition' : 'competition',
                            $completed->status === 'completed' && ! $completed->is_npc ? $completed->completed_at : null,
                            competitionWin: $won && ! $show,
                            exhibitionWin: $won && $show,
                        );
                    }, onlyAffectedAchievements: true);
                    if ($pet->activity_token === $entry->operation_token) {
                        $pet->clearActivity();
                        $pet->last_activity_at = $event->ends_at;
                        $pet->save();
                    }
                }
            }
        }
        if ($event->discipline === GameEventDiscipline::Conformation->value) {
            $this->exhibitionAwards->recordBreedTitles($event);
        }
        $this->finish($event, $owners, $pets, $winningPetIds, $at, $entryIds);
    }

    /**
     * @param  Collection<int,User>  $owners
     * @param  Collection<int,Pet>  $pets
     * @param  list<int>  $winningPetIds
     * @param  list<int>  $entryIds
     */
    private function finish(GameEvent $event, Collection $owners, Collection $pets, array $winningPetIds, CarbonImmutable $at, array $entryIds): void
    {
        $owners->load('telegramAccount:id,user_id');
        if ($winningPetIds !== []) {
            $breederIds = BreedingLitter::query()->whereNotNull('delivered_at')
                ->whereHas('puppies', fn (Builder $query): Builder => $query->whereIn('pet_id', $winningPetIds))
                ->whereIn('initiator_id', $owners->keys())->pluck('initiator_id')->unique();
            foreach ($breederIds as $breederId) {
                $breeder = $owners->get($breederId);
                if ($breeder !== null) {
                    $this->progress->refreshAchievements($breeder, [AchievementMetric::TitledOffspring], notifyOnUnlock: true);
                }
            }
        }
        $event->update(['status' => 'settled', 'settled_at' => $at]);
        foreach ($event->entries()->whereKey($entryIds)->where('status', 'completed')->where('is_npc', false)->whereIn('user_id', $owners->keys())->orderBy('id')->get() as $entry) {
            $owner = $owners->get($entry->user_id);
            if ($owner !== null) {
                $savedName = $entry->snapshot['name'] ?? null;
                $petName = is_string($savedName) && $savedName !== '' ? $savedName : $pets->get($entry->pet_id)?->name;
                $this->notifications->eventCompleted($owner, $event->id, $event->discipline,
                    GameEventDiscipline::from($event->discipline)->isExhibition(), $petName);
            }
        }
    }

    private function recordCareer(GameEvent $event, GameEventEntry $entry, Pet $pet, bool $eliminated): void
    {
        $win = $entry->rank === 1 && ! $eliminated;
        $record = PetSportRecord::query()->firstOrCreate(['pet_id' => $pet->id, 'discipline' => $event->discipline], ['starts' => 0, 'wins' => 0, 'experience' => 0, 'tier' => 0]);
        $record->starts++;
        $record->wins += (int) $win;
        $record->experience = min(1000000, $record->experience + ($eliminated ? 2 : ($win ? 10 : 5)));
        $record->tier = max($record->tier, $record->experience >= 90 ? 2 : ($record->experience >= 30 ? 1 : 0));
        $record->save();
        if ($event->discipline === GameEventDiscipline::Conformation->value && isset($entry->snapshot['exhibition_class'])) {
            $this->exhibitionAwards->recordPlace($event, $entry);
        } elseif ($win) {
            PetTitle::query()->firstOrCreate(['game_event_entry_id' => $entry->id, 'code' => $event->discipline.'_'.$event->frequency.'_winner'], [
                'pet_id' => $pet->id, 'discipline' => $event->discipline, 'frequency' => $event->frequency,
                'awarded_at' => $event->ends_at,
            ]);
        }
    }
}
