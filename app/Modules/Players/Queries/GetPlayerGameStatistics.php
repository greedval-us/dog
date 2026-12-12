<?php

namespace App\Modules\Players\Queries;

use App\Models\GameEventEntry;
use App\Models\User;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use App\Modules\Pets\Enums\GameEventDiscipline;
use App\Modules\Players\DTO\PlayerGameStatisticsData;
use App\Modules\Players\Enums\AchievementMetric;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class GetPlayerGameStatistics
{
    /** Lifetime ownership follows the saved receipt, including dogs and puppies later transferred.
     *
     * @param  list<AchievementMetric>|null  $metrics  Null returns all public statistics.
     */
    public function handle(User $user, ?array $metrics = null): PlayerGameStatisticsData
    {
        $events = $this->requested($metrics, AchievementMetric::EVENTS)
            ? $this->eventTotals([$user->id])[$user->id] : [];
        $events['competitionWins'] = max((int) $user->competition_wins, $events['competitionWins'] ?? 0);
        $events['exhibitionWins'] = max((int) $user->exhibition_wins, $events['exhibitionWins'] ?? 0);

        return new PlayerGameStatisticsData(
            ...$events,
            ...($metrics === null ? $this->titles($user) : []),
            ...$this->breeding($user, $metrics),
            ammunitionPurchases: $this->requested($metrics, [AchievementMetric::AmmunitionPurchases])
                ? $this->ammunitionPurchases($user) : 0,
        );
    }

    /**
     * @param  list<int>  $ownerIds
     * @return array<int, array<string, int>>
     */
    public function eventTotals(array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }

        $successful = GameEventEntry::NOT_ELIMINATED_SQL;
        $rows = $this->completedEntries()->whereIn('entries.user_id', $ownerIds)
            ->select(['entries.user_id', 'events.discipline', 'events.frequency'])
            ->selectRaw('count(*) AS starts')
            ->selectRaw("count(*) FILTER (WHERE entries.rank BETWEEN 1 AND 3 AND {$successful}) AS podiums")
            ->selectRaw("count(*) FILTER (WHERE entries.rank = 1 AND {$successful}) AS wins")
            ->selectRaw("COALESCE(sum(entries.prize) FILTER (WHERE entries.rank > 0 AND {$successful}), 0) AS prize_coins")
            ->selectRaw('COALESCE(sum(entries.fee), 0) AS fee_coins')
            ->groupBy('entries.user_id', 'events.discipline', 'events.frequency')->get();

        $totals = array_fill_keys($ownerIds, []);
        foreach ($rows as $row) {
            $discipline = GameEventDiscipline::from($row->discipline);
            $group = $discipline->isExhibition() ? 'exhibition' : 'competition';
            $counts = [
                $group.'Starts' => (int) $row->starts,
                $group.'Podiums' => (int) $row->podiums,
                $group.'Wins' => (int) $row->wins,
                $discipline->value.'Wins' => (int) $row->wins,
                'eventPrizeCoins' => (int) $row->prize_coins,
                'eventFeesCoins' => (int) $row->fee_coins,
            ];
            if ($discipline === GameEventDiscipline::Progeny) {
                $counts['progenyStarts'] = (int) $row->starts;
            }
            if (in_array($row->frequency, ['weekly', 'monthly'], true)) {
                $counts[$row->frequency.'EventWins'] = (int) $row->wins;
            }
            foreach ($counts as $key => $count) {
                $totals[$row->user_id][$key] = ($totals[$row->user_id][$key] ?? 0) + $count;
            }
        }

        return $totals;
    }

    /** @return array{titlesCount:int, titledDogsCount:int} */
    private function titles(User $user): array
    {
        $titles = $this->earnedTitles()->where('entries.user_id', $user->id)
            ->selectRaw('count(*) AS titles_count, count(DISTINCT titles.pet_id) AS dogs_count')->firstOrFail();

        return ['titlesCount' => (int) $titles->titles_count, 'titledDogsCount' => (int) $titles->dogs_count];
    }

    /**
     * @param  list<AchievementMetric>|null  $metrics
     * @return array<string, int>
     */
    private function breeding(User $user, ?array $metrics): array
    {
        $statistics = [];
        if ($this->requested($metrics, [AchievementMetric::LittersBorn])) {
            $litters = DB::table('breeding_litters')->where('initiator_id', $user->id)
                ->selectRaw('count(*) AS started, count(delivered_at) AS born')->firstOrFail();
            $statistics['littersStarted'] = (int) $litters->started;
            $statistics['littersBorn'] = (int) $litters->born;
        }
        if ($this->requested($metrics, [AchievementMetric::PuppiesBorn])) {
            $statistics['puppiesBorn'] = DB::table('puppies')->join('breeding_litters AS litters', 'litters.id', '=', 'puppies.litter_id')
                ->where('litters.initiator_id', $user->id)->whereNotNull('litters.delivered_at')->count();
        }
        if ($this->requested($metrics, [AchievementMetric::PuppiesKept, AchievementMetric::PuppiesSold])) {
            $statistics += $this->placements($user);
        }
        if ($this->requested($metrics, [AchievementMetric::TitledOffspring])) {
            $statistics += $this->offspring($user);
        }

        return $statistics;
    }

    /** @return array{puppiesKept:int, puppiesPurchased:int, puppiesSold:int, puppySalesCoins:int} */
    private function placements(User $user): array
    {
        $placements = DB::table('puppy_placements')->whereIn('kind', ['keep', 'purchase']);
        $placements->where(fn (Builder $query): Builder => $query->where('user_id', $user->id)->orWhere('seller_id', $user->id));
        $totals = $placements
            ->selectRaw("count(CASE WHEN kind = 'keep' AND user_id = ? THEN 1 END) AS kept", [$user->id])
            ->selectRaw("count(CASE WHEN kind = 'purchase' AND user_id = ? THEN 1 END) AS purchased", [$user->id])
            ->selectRaw("count(CASE WHEN kind = 'purchase' AND seller_id = ? AND user_id IS NOT NULL AND user_id <> seller_id THEN 1 END) AS sold", [$user->id])
            ->selectRaw("COALESCE(sum(CASE WHEN kind = 'purchase' AND seller_id = ? AND user_id IS NOT NULL AND user_id <> seller_id THEN price ELSE 0 END), 0) AS sale_coins", [$user->id])->firstOrFail();

        return [
            'puppiesKept' => (int) $totals->kept,
            'puppiesPurchased' => (int) $totals->purchased,
            'puppiesSold' => (int) $totals->sold,
            'puppySalesCoins' => (int) $totals->sale_coins,
        ];
    }

    /** @return array{titledOffspring:int, winningTitledOffspring:int} */
    private function offspring(User $user): array
    {
        $titles = $this->earnedTitles()->select(['titles.pet_id', 'entries.rank']);
        $offspring = DB::table('puppies')
            ->join('breeding_litters AS litters', 'litters.id', '=', 'puppies.litter_id')
            ->joinSub($titles, 'earned', 'earned.pet_id', '=', 'puppies.pet_id')
            ->where('litters.initiator_id', $user->id)->whereNotNull('litters.delivered_at')
            ->selectRaw('count(DISTINCT puppies.id) AS titled, count(DISTINCT puppies.id) FILTER (WHERE earned.rank = 1) AS winning')
            ->firstOrFail();

        return ['titledOffspring' => (int) $offspring->titled, 'winningTitledOffspring' => (int) $offspring->winning];
    }

    private function ammunitionPurchases(User $user): int
    {
        return DB::table('item_purchases')->where('user_id', $user->id)
            ->whereRaw("json_typeof(item_snapshot->'characteristics'->'competition') = 'object'")->count();
    }

    /** A cumulative championship can be completed by a result outside the podium. */
    private function earnedTitles(): Builder
    {
        return $this->completedEntries()
            ->join('pet_titles AS titles', 'titles.game_event_entry_id', '=', 'entries.id')
            ->whereRaw(GameEventEntry::NOT_ELIMINATED_SQL)
            ->where(fn (Builder $titles) => $titles->where('titles.kind', 'championship')
                ->orWhere(fn (Builder $legacy) => $legacy->where('titles.kind', 'legacy')->where('entries.rank', 1)));
    }

    private function completedEntries(): Builder
    {
        return DB::table('game_event_entries AS entries')->join('game_events AS events', 'events.id', '=', 'entries.game_event_id')
            ->where('entries.is_npc', false)->whereNotNull('entries.user_id')
            ->where('entries.status', 'completed')->whereNotNull('entries.completed_at')
            ->whereNotNull('entries.result')
            ->where(fn (Builder $query) => $query->where('entries.rank', '>', 0)
                ->orWhere(fn (Builder $unplaced) => $unplaced->whereNull('entries.rank')
                    ->where('events.rules->version', RegulatedEventSimulator::VERSION)->where('entries.result->version', RegulatedEventSimulator::VERSION)
                    ->whereRaw("json_typeof(entries.result->'qualified') = 'boolean' AND json_typeof(entries.result->'eliminated') = 'boolean'")))
            ->where('events.status', '<>', 'cancelled');
    }

    /**
     * @param  list<AchievementMetric>|null  $metrics
     * @param  list<AchievementMetric>  $group
     */
    private function requested(?array $metrics, array $group): bool
    {
        if ($metrics === null) {
            return true;
        }
        foreach ($group as $metric) {
            if (in_array($metric, $metrics, true)) {
                return true;
            }
        }

        return false;
    }
}
