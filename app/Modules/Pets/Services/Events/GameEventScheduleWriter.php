<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\GameEvent;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\Calculators\RegulatedEventSimulator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class GameEventScheduleWriter
{
    public function __construct(private GameEventRoster $roster, private RegulatedEventRules $rules) {}

    /**
     * @param  array{discipline:string, frequency:string, starts_at:CarbonImmutable}  $identity
     * @param  array{registration_opens_at:CarbonImmutable, closes_at:CarbonImmutable, ends_at:CarbonImmutable, rules:array<string,mixed>}  $attributes
     */
    public function store(array $identity, array $attributes, CarbonImmutable $at): void
    {
        $event = GameEvent::query()->where($identity)->first();
        if ($event !== null) {
            $this->upgradeEmptyRegistration($event, $attributes['rules'], $at);

            return;
        }

        DB::transaction(function () use ($identity, $attributes, $at): void {
            $created = GameEvent::query()->createOrFirst($identity, [
                ...$attributes, 'status' => 'registration', 'seed' => bin2hex(random_bytes(16)),
            ]);
            if (! $created->wasRecentlyCreated) {
                return;
            }
            $this->roster->initialize($created);
            if ($created->discipline === 'conformation') {
                $this->groupRings($created, $at);
            }
        }, attempts: 3);
    }

    public function refreshRegistration(GameEvent $event, CarbonImmutable $at, bool $withRings): void
    {
        $refreshRings = $withRings && $event->discipline === 'conformation' && ($event->rules['version'] ?? null) === RegulatedEventSimulator::VERSION;
        if ($event->status !== 'registration' || ! $event->closes_at->isAfter($at) || (! $refreshRings && ! $this->roster->needsInitialization($event))) {
            return;
        }

        DB::transaction(function () use ($event, $at, $refreshRings): void {
            $locked = GameEvent::query()->whereKey($event->id)->where('status', 'registration')
                ->where('closes_at', '>', $at->utc())->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            if ($refreshRings && ($locked->rules['version'] ?? null) === RegulatedEventSimulator::VERSION) {
                $this->groupRings($locked, $at);
            }
            $this->roster->initialize($locked);
        }, attempts: 3);
    }

    public function cancelLegacyRings(CarbonImmutable $at): void
    {
        GameEvent::query()->where('discipline', 'progeny')->where('status', 'registration')->where('closes_at', '>', $at->utc())
            ->where(fn ($query) => $query->whereNull('rules->regulation->format')->orWhere('rules->regulation->format', '!=', 'progeny_ring'))
            ->whereDoesntHave('entries')->update(['status' => 'cancelled']);
    }

    /** The caller owns the show row. An existing ring keeps its published times across configuration changes. */
    private function groupRings(GameEvent $show, CarbonImmutable $at): void
    {
        $existing = GameEvent::query()->where('closes_at', $show->closes_at)
            ->where('rules->linked_show_id', $show->id)->orderBy('id')->get();
        $freezeAt = $show->ends_at;
        foreach (config('game-events.progeny_ring.disciplines', ['progeny', 'couple', 'breeders']) as $discipline) {
            $ring = $existing->firstWhere('discipline', $discipline);
            $regulation = [...$show->rules['regulation'], 'rank' => $discipline, 'format' => $discipline.'_ring'];
            $rules = ['version' => RegulatedEventSimulator::VERSION, 'fee' => $show->rules['fee'], 'prizes' => $show->rules['prizes'],
                'energy_cost' => config('game-events.progeny_ring.energy_cost', 5), 'field_size' => $show->rules['field_size'], 'starting_npc_count' => 0, 'linked_show_id' => $show->id,
                'group_freezes_at' => $ring?->rules['group_freezes_at'] ?? $freezeAt->utc()->toIso8601String(),
                'simulation' => $show->rules['simulation'] ?? $this->rules->simulationBalance(),
                'stages' => $this->rules->stages($discipline, $regulation, []), 'regulation' => $regulation];
            if ($ring === null) {
                $startsAt = $freezeAt->addMinutes(config('game-events.progeny_ring.delay_minutes', 10));
                do {
                    $ring = GameEvent::query()->firstOrCreate(['discipline' => $discipline, 'frequency' => $show->frequency, 'starts_at' => $startsAt], [
                        'status' => 'registration', 'registration_opens_at' => $show->registration_opens_at, 'closes_at' => $show->closes_at,
                        'ends_at' => $startsAt->addMinutes(config('game-events.duration_minutes', 10)), 'rules' => $rules, 'seed' => bin2hex(random_bytes(16)),
                    ]);
                    $startsAt = $startsAt->addMinute();
                } while (($ring->rules['linked_show_id'] ?? null) !== $show->id);
            }
            $this->upgradeEmptyRegistration($ring, $rules, $at);
            $freezeAt = $ring->ends_at;
        }
    }

    /** @param  array<string, mixed>  $rules */
    private function upgradeEmptyRegistration(GameEvent $event, array $rules, CarbonImmutable $at): void
    {
        if ($this->needsUpgrade($event, $rules)) {
            DB::transaction(function () use ($event, $rules, $at): void {
                $locked = GameEvent::query()->lockForUpdate()->findOrFail($event->id);
                if ($this->needsUpgrade($locked, $rules) && $locked->status === 'registration' && $locked->closes_at->isAfter($at)
                    && ! $locked->entries()->where(fn ($entries) => $entries->where('is_npc', false)->orWhere('status', '!=', 'registered'))->exists()) {
                    if (! isset($rules['linked_show_id']) && ! $this->versionChanged($locked, $rules)) {
                        $locked->update(['rules' => [...$locked->rules, 'fee' => $rules['fee']]]);
                    } else {
                        $locked->entries()->where('is_npc', true)->where('status', 'registered')->delete();
                        $locked->update(['rules' => $rules]);
                        $this->roster->initialize($locked);
                    }
                    if ($locked->discipline === 'conformation') {
                        $this->groupRings($locked, $at);
                    }
                }
            }, attempts: 3);
        }
    }

    /** @param array<string, mixed> $rules */
    private function needsUpgrade(GameEvent $event, array $rules): bool
    {
        if (isset($rules['linked_show_id'])) {
            return ($event->rules['linked_show_id'] ?? null) === $rules['linked_show_id'] && $event->rules != $rules;
        }

        return ($event->rules['fee'] ?? null) !== $rules['fee'] || $this->versionChanged($event, $rules);
    }

    /** @param array<string, mixed> $rules */
    private function versionChanged(GameEvent $event, array $rules): bool
    {
        return ($event->rules['version'] ?? 0) !== $rules['version']
            || ($event->rules['regulation']['version'] ?? 0) !== ($rules['regulation']['version'] ?? 0);
    }
}
