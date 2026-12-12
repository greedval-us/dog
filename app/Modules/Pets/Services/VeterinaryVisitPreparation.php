<?php

namespace App\Modules\Pets\Services;

use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\VeterinaryRules;
use App\Modules\Pets\DTO\PreparedVeterinaryVisit;
use App\Modules\Pets\DTO\PurchaseVeterinaryServiceData;
use App\Modules\Pets\Enums\VeterinaryService;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetLastVeterinaryVisit;
use App\Modules\Pets\Queries\GetVeterinaryServices;

final class VeterinaryVisitPreparation
{
    public function __construct(
        private GetVeterinaryServices $services,
        private GetLastVeterinaryVisit $lastVisit,
        private VeterinaryRules $rules,
        private PetDecayCalculator $decay,
        private PetLifecycleSynchronization $lifecycle,
    ) {}

    /** The caller holds the owner and pet locks. Treatment also locks the active episode. */
    public function prepare(User $owner, Pet $pet, PurchaseVeterinaryServiceData $data): PreparedVeterinaryVisit
    {
        $reason = $this->rules->petUnavailableReason($owner->status, true, ! $pet->isActive(), $pet->isBusy());
        if ($reason !== null) {
            throw new PetUnavailable($reason);
        }

        $definition = $this->services->forService($data->service);
        if (! $definition->validPrice || $definition->price !== $data->expectedPrice) {
            throw new PetUnavailable('The price has changed. Refresh the page before purchasing.');
        }

        $at = now()->startOfSecond();
        $this->lifecycle->assertCanAdvance($owner, $at);
        $pet->advanceTo($at, $this->decay);
        if (! $pet->isActive()) {
            throw new PetUnavailable('This dog is no longer active.');
        }

        if ($data->service === VeterinaryService::Treatment) {
            $episode = $pet->diseaseEpisodes()->with('disease')->lockForUpdate()->find($data->diseaseEpisodeId);
            if ($episode === null || $episode->ended_at !== null) {
                throw new PetUnavailable('This disease is no longer awaiting treatment. Refresh the page.');
            }

            return new PreparedVeterinaryVisit($definition, $at, episode: $episode);
        }

        $last = $this->lastVisit->handle($pet->id, $data->service);
        $reason = $this->rules->cooldownReason($data->service, $last?->available_at?->getTimestamp(), $at->getTimestamp());
        if ($reason !== null) {
            throw new PetUnavailable($reason);
        }

        return new PreparedVeterinaryVisit($definition, $at, availableAt: $at->addDays(max(1, $definition->intervalDays)));
    }
}
