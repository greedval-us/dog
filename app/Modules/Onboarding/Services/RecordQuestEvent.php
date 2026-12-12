<?php

namespace App\Modules\Onboarding\Services;

use App\Models\User;
use App\Modules\Onboarding\QuestJournal;
use Illuminate\Container\Attributes\Bind;

#[Bind(QuestJournal::class)]
interface RecordQuestEvent
{
    public function record(User $user, string $event): void;
}
