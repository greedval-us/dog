<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GameEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;

/**
 * @property int $id
 * @property string $discipline
 * @property string $frequency
 * @property string $status
 * @property CarbonImmutable $registration_opens_at
 * @property CarbonImmutable $closes_at
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $settled_at
 * @property string $seed
 * @property array<string, mixed> $rules
 */
#[Fillable(['discipline', 'frequency', 'status', 'registration_opens_at', 'closes_at', 'starts_at', 'ends_at', 'settled_at', 'seed', 'rules'])]
class GameEvent extends Model
{
    /** @use HasFactory<GameEventFactory> */
    use HasFactory;

    /** @return HasMany<GameEventEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(GameEventEntry::class);
    }

    /** @return 'scheduled'|'locked'|'completed'|'cancelled' */
    public function calendarStatus(): string
    {
        return match ($this->status) {
            'registration' => 'scheduled', 'frozen' => 'locked', 'settled' => 'completed', default => 'cancelled',
        };
    }

    /** @param Builder<GameEvent> $query */
    #[Scope]
    protected function linkedShowFinals(Builder $query): void
    {
        $query->join('game_events as calendar_shows', function (JoinClause $join): void {
            $join->on('calendar_shows.closes_at', '=', 'game_events.closes_at')
                ->on('calendar_shows.ends_at', '<=', 'game_events.starts_at')
                ->whereRaw("(game_events.rules->'linked_show_id')::text = calendar_shows.id::text");
        })->where('calendar_shows.discipline', 'conformation')->where('calendar_shows.id', '>', 0)
            ->whereRaw("(calendar_shows.rules->'version')::text = '3'")
            ->whereRaw("(game_events.rules->'version')::text = '3'")
            ->whereIn('game_events.discipline', ['couple', 'breeders', 'progeny'])
            ->whereRaw("(game_events.rules->'regulation'->>'format') = (game_events.discipline || '_ring')");
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['rules' => 'array', 'registration_opens_at' => 'immutable_datetime', 'closes_at' => 'immutable_datetime', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'settled_at' => 'immutable_datetime'];
    }
}
