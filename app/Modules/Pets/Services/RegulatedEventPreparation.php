<?php

namespace App\Modules\Pets\Services;

use App\Models\GameEvent;
use App\Models\GameEventEntry;
use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\DTO\PreparedRegulatedEvent;
use App\Modules\Pets\DTO\RegulatedEventCalculation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use LogicException;
use Throwable;

final class RegulatedEventPreparation
{
    public function __construct(private RegulatedEventResults $calculator) {}

    public function prepare(GameEvent $event): ?PreparedRegulatedEvent
    {
        $entries = $event->entries()->where('status', 'frozen')->orderBy('id')->get();
        $placements = Config::integer('event_regulations.regulations.shows.placements');
        $fingerprint = $this->fingerprint($event, $entries, $placements);
        try {
            $result = $this->calculate($event, $entries, $placements);
        } catch (Throwable) {
            // The two unlocked reads can straddle a change of rules and roster.
            // Recheck under the event lock; a genuinely invalid current input still fails there.
            return null;
        }

        return new PreparedRegulatedEvent($fingerprint, $result);
    }

    /** @param Collection<int,GameEventEntry> $entries */
    public function matches(PreparedRegulatedEvent $prepared, GameEvent $event, Collection $entries): bool
    {
        return $prepared->fingerprint === $this->fingerprint($event, $entries, Config::integer('event_regulations.regulations.shows.placements'));
    }

    /** @param Collection<int,GameEventEntry> $entries Ordered frozen rows. */
    public function calculate(GameEvent $event, Collection $entries, ?int $placements = null): RegulatedEventCalculation
    {
        $inputs = [];
        foreach ($entries as $entry) {
            $inputs[] = ['id' => $entry->id, 'operation_token' => $entry->operation_token, 'is_npc' => $entry->is_npc,
                'division' => $entry->division, 'plan' => $entry->plan,
                'snapshot' => $entry->snapshot ?? throw new LogicException('A frozen regulated entry must have a snapshot.')];
        }

        return $this->calculator->calculate($event->discipline, $event->rules, $event->seed, $inputs,
            $event->isGroupRing(), $placements ?? Config::integer('event_regulations.regulations.shows.placements'));
    }

    /** @param Collection<int,GameEventEntry> $entries */
    private function fingerprint(GameEvent $event, Collection $entries, int $placements): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, serialize([$event->id, $event->status, $event->discipline, $event->frequency, $event->seed,
            $event->getRawOriginal('closes_at'), $event->getRawOriginal('starts_at'), $event->getRawOriginal('ends_at'),
            $event->getRawOriginal('rules'), $placements]));
        foreach ($entries as $entry) {
            if ($entry->status === 'frozen') {
                hash_update($hash, serialize([$entry->id, $entry->status, $entry->operation_token, $entry->user_id, $entry->pet_id,
                    $entry->is_npc, $entry->division, $entry->getRawOriginal('plan'), $entry->getRawOriginal('snapshot')]));
            }
        }

        return hash_final($hash);
    }
}
