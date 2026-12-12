<?php

namespace App\Modules\Pets\Enums;

enum PuppyStatus: string
{
    case Unborn = 'unborn';
    case Pending = 'pending';
    case Listed = 'listed';
    case Kennel = 'kennel';
    case Placed = 'placed';

    public const array AWAITING_DECISION = [self::Pending, self::Listed];

    public function awaitsDecision(): bool
    {
        return in_array($this, self::AWAITING_DECISION, true);
    }
}
