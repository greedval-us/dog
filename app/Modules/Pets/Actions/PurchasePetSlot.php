<?php

namespace App\Modules\Pets\Actions;

use App\Models\User;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\DTO\PurchasePetSlotData;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetPetSlotPrices;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerWallet;
use Illuminate\Support\Facades\DB;

final class PurchasePetSlot
{
    public function __construct(private PlayerWallet $wallet, private RecordQuestEvent $journal, private GetPetSlotPrices $prices) {}

    public function handle(User $user, PurchasePetSlotData $data): void
    {
        DB::transaction(function () use ($user, $data): void {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);

            $price = $this->prices->handle()[$data->slot][$data->currency] ?? null;
            if ($price === null) {
                throw new PetUnavailable('This dog slot is unavailable.');
            }

            if ($data->slot <= $owner->pet_slots) {
                return;
            }

            if ($data->slot !== $owner->pet_slots + 1) {
                throw new PetUnavailable('Unlock dog slots in order.');
            }

            if ($price !== $data->expectedPrice) {
                throw new PetUnavailable('The price has changed. Refresh the page before purchasing.');
            }

            try {
                $this->wallet->change($owner, $data->currency, -$price, 'pet-slot:'.$data->slot, 'pet_slot_purchase');
            } catch (InsufficientFunds) {
                throw new PetUnavailable('You do not have enough currency for this dog slot.');
            }

            User::query()->whereKey($owner->id)->update(['pet_slots' => $data->slot]);
            $this->journal->record($owner, 'slot.unlocked');
        }, 3);
    }
}
