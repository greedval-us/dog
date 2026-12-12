<?php

namespace App\Modules\Pets\Services\Events;

use App\Models\DogWorkShift;
use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Enums\PetActivity;
use App\Modules\Pets\Services\DogWorkCompletion;
use App\Modules\Pets\Services\PetCareCompletion;
use App\Modules\Pets\Services\PetLifecycleSynchronization;
use Carbon\CarbonImmutable;

final class PriorPetActivity
{
    public function __construct(
        private PetLifecycleSynchronization $lifecycle,
        private PetDecayCalculator $decay,
        private PetCareCompletion $careCompletion,
        private DogWorkCompletion $workCompletion,
    ) {}

    /**
     * The event processor holds the owner and pet locks.
     *
     * @param  array<string, int>  $thresholds
     */
    public function complete(User $owner, Pet $pet, CarbonImmutable $closedAt, array &$thresholds): void
    {
        if ($pet->activity_token !== null && $pet->activity === PetActivity::Work) {
            $shift = DogWorkShift::query()->where('pet_id', $pet->id)->where('activity_token', $pet->activity_token)
                ->whereNull('completed_at')->whereNull('cancelled_at')->where('ends_at', '<=', $closedAt)->lockForUpdate()->first();
            if ($shift !== null) {
                $this->workCompletion->complete($owner, $pet, $shift, $closedAt);
                $pet->refresh();
            }
        } elseif ($pet->activity_token !== null && ! in_array($pet->activity, [PetActivity::Competition, PetActivity::Exhibition], true)) {
            $care = PetCareAction::query()->where('pet_id', $pet->id)->where('activity_token', $pet->activity_token)
                ->whereNull('completed_at')->whereNull('cancelled_at')->where('ends_at', '<=', $closedAt)->lockForUpdate()->first();
            if ($care !== null) {
                $this->careCompletion->complete($owner, $pet, $care, $closedAt, $thresholds);
                $pet->unsetRelation('activeDiseaseEpisodes');
            }
        }
        $pet->advanceTo($closedAt, $this->decay);
        if ($pet->archivedAt() !== null) {
            $this->lifecycle->persist($pet);
        }
    }
}
