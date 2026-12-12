<?php

namespace App\Modules\Players\DTO;

use App\Models\Achievement;

final readonly class EventAchievementData
{
    /**
     * @param  list<Achievement>|null  $pending
     * @param  array<string, int>|null  $totals
     */
    public function __construct(public ?array $pending, public ?array $totals) {}

    public function historyOnly(): self
    {
        return new self(null, $this->totals);
    }
}
