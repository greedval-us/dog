<?php

namespace App\Modules\Pets\Actions;

use App\Models\CurrencyTransaction;
use App\Models\Pet;
use App\Models\PetSkill;
use App\Models\PetSkillLesson;
use App\Models\Skill;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\SkillRules;
use App\Modules\Pets\DTO\PetHistoryChange;
use App\Modules\Pets\DTO\PetStatSnapshot;
use App\Modules\Pets\DTO\TrainPetSkillData;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Queries\GetPetStatSnapshot;
use App\Modules\Pets\Services\PetEventReservation;
use App\Modules\Pets\Services\PetHistoryRecorder;
use App\Modules\Pets\Services\PetLifecycleSynchronization;
use App\Modules\Players\DTO\PlayerProgressFact;
use App\Modules\Players\Enums\PlayerStatus;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @phpstan-import-type SkillLevel from SkillRules */
final class TrainPetSkill
{
    public function __construct(
        private PlayerWallet $wallet,
        private SkillRules $rules,
        private PetDecayCalculator $decay,
        private GetPetStatSnapshot $getAttributes,
        private PetHistoryRecorder $history,
        private PlayerProgress $progress,
        private PetLifecycleSynchronization $lifecycle,
        private PetEventReservation $reservations,
    ) {}

    public function handle(User $user, int $petId, TrainPetSkillData $data): PetSkillLesson
    {
        $token = strtolower($data->token);
        if (! Str::isUuid($token) || $petId < 1 || $data->skillId < 1 || $data->level < 1
            || $data->level > SkillRules::MAX_LEVEL || $data->expectedPrice < 1) {
            throw new PetUnavailable('Invalid skill lesson.');
        }
        $this->lifecycle->synchronizeOwner($user);

        return DB::transaction(function () use ($user, $petId, $data, $token): PetSkillLesson {
            $owner = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($owner->status !== PlayerStatus::Active) {
                throw new PetUnavailable('Your account is blocked.');
            }

            $existing = $this->replay($owner, $petId, $data, $token);
            if ($existing !== null) {
                return $existing;
            }

            $operationKey = 'skill-lesson:'.$token;
            if (CurrencyTransaction::query()->whereBelongsTo($owner)->where('operation_key', $operationKey)->exists()) {
                throw new PetUnavailable('This lesson was already paid for, but its receipt is unavailable.');
            }

            $pet = $this->lockAvailablePet($owner, $petId);
            [$skill, $currentLevel, $level, $at] = $this->nextLesson($pet, $data);
            if ($level['price'] !== $data->expectedPrice) {
                throw new PetUnavailable('The lesson price has changed. Refresh the page.');
            }

            $attributes = $this->advanceAndCheckRequirements($owner, $pet, $at, $level['requirements']);
            $entry = $this->payInstructor($owner, $level['price'], $operationKey);
            $cooldownUntil = $this->applyLesson($pet, $data, $at);

            $lesson = PetSkillLesson::query()->create([
                'user_id' => $owner->id, 'pet_id' => $pet->id, 'skill_id' => $skill->id,
                'level' => $data->level, 'price_paid' => $level['price'],
                'requirements' => $this->rules->requiredValues($attributes, $level['requirements']),
                'token' => $token, 'trained_at' => $at, 'cooldown_until' => $cooldownUntil,
                'currency_transaction_id' => $entry->id,
            ]);
            $this->recordProgress($owner, $pet, $skill, $lesson, $currentLevel);

            return $lesson;
        }, attempts: 3);
    }

    private function replay(User $owner, int $petId, TrainPetSkillData $data, string $token): ?PetSkillLesson
    {
        $existing = PetSkillLesson::query()->where('user_id', $owner->id)->where('token', $token)->first();
        if ($existing !== null && ($existing->pet_id !== $petId || $existing->skill_id !== $data->skillId
            || $existing->level !== $data->level || $existing->price_paid !== $data->expectedPrice)) {
            throw new PetUnavailable('This token was already used for a different skill lesson.');
        }

        return $existing;
    }

    private function lockAvailablePet(User $owner, int $petId): Pet
    {
        $pet = $owner->pets()->lockForUpdate()->findOrFail($petId);
        if (! $pet->isActive() && $pet->retired_at === null) {
            throw new PetUnavailable('This dog is no longer active.');
        }
        if ($pet->retired_at !== null) {
            throw new PetUnavailable('Retired dogs cannot learn skills.');
        }
        if ($pet->isBusy()) {
            throw new PetUnavailable('Finish your dog’s current activity before a skill lesson.');
        }

        return $pet;
    }

    /** @return array{Skill, int, SkillLevel, CarbonImmutable} */
    private function nextLesson(Pet $pet, TrainPetSkillData $data): array
    {
        $skill = Skill::query()->sharedLock()->find($data->skillId);
        $levels = $skill?->levels;
        if ($skill === null || ! $skill->is_active || ! $this->rules->valid($levels)) {
            throw new PetUnavailable('This skill is unavailable.');
        }
        $progress = PetSkill::query()->where('pet_id', $pet->id)->where('skill_id', $skill->id)->first();
        $currentLevel = $progress->level ?? 0;
        if ($currentLevel >= SkillRules::MAX_LEVEL) {
            throw new PetUnavailable('Your dog has mastered all levels of this skill.');
        }
        if ($data->level !== $currentLevel + 1) {
            throw new PetUnavailable('Learn skill levels in order. Refresh the page.');
        }

        $at = now()->startOfSecond()->toImmutable();
        $this->reservations->assertAvailable($pet, $at, $at->addSeconds(SkillRules::LESSON_RESERVATION_SECONDS));
        if ($progress?->cooldown_until?->greaterThan($at)) {
            throw new PetUnavailable('Wait for the cooldown between lessons for the same skill.');
        }

        return [$skill, $currentLevel, $levels[$currentLevel], $at];
    }

    /** @param array<string, int> $requirements */
    private function advanceAndCheckRequirements(User $owner, Pet $pet, CarbonImmutable $at, array $requirements): PetStatSnapshot
    {
        $this->lifecycle->assertCanAdvance($owner, $at);
        $pet->advanceTo($at, $this->decay);
        if (! $pet->isActive()) {
            throw new PetUnavailable('This dog is no longer active.');
        }
        $attributes = $this->getAttributes->handle($pet);
        if (! $this->rules->meets($attributes, $requirements)) {
            throw new PetUnavailable('Raise your dog’s attributes to the lesson requirements.');
        }

        return $attributes;
    }

    private function payInstructor(User $owner, int $price, string $operationKey): CurrencyTransaction
    {
        try {
            return $this->wallet->change($owner, 'coins', -$price, $operationKey, 'skill_lesson');
        } catch (InsufficientFunds) {
            throw new PetUnavailable('You do not have enough coins to pay the instructor.');
        }
    }

    private function applyLesson(Pet $pet, TrainPetSkillData $data, CarbonImmutable $at): CarbonImmutable
    {
        $cooldownUntil = $at->addSeconds(SkillRules::COOLDOWN_SECONDS);
        $pet->skills()->syncWithoutDetaching([$data->skillId => [
            'level' => $data->level, 'last_trained_at' => $at, 'cooldown_until' => $cooldownUntil,
        ]]);
        $pet->save();

        return $cooldownUntil;
    }

    private function recordProgress(User $owner, Pet $pet, Skill $skill, PetSkillLesson $lesson, int $previousLevel): void
    {
        $experienceAwarded = $this->progress->award($owner, $lesson, fn (PetSkillLesson $completed): PlayerProgressFact => new PlayerProgressFact(
            code: 'skill_training', completedAt: $completed->trained_at, training: true,
        ));
        $this->history->record($pet, 'skill_training', 'skill:'.$lesson->id.':completed', $lesson->trained_at, [
            'stage' => 'completed', 'name' => $skill->name, 'level' => $lesson->level, 'experienceAwarded' => $experienceAwarded,
            'durationSeconds' => 0, 'coins' => -$lesson->price_paid,
            'changes' => [PetHistoryChange::points('skill_level', $previousLevel, $lesson->level)->toArray()],
        ]);
    }
}
