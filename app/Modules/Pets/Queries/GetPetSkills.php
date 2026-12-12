<?php

namespace App\Modules\Pets\Queries;

use App\Models\Skill;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\PetReservationRules;
use App\Modules\Pets\Calculators\SkillRules;
use App\Modules\Players\Enums\PlayerStatus;
use Illuminate\Support\Str;

/**
 * @phpstan-type SkillLevelView array{price: int, requirements: array<string, int>, requirementPercentages: array<string, int>}
 * @phpstan-type SkillView array{id: int, code: string, name: string, description: string, level: int, active: bool, activeRequirements: array<string, int>, activeRequirementPercentages: array<string, int>, levels: list<SkillLevelView>, cooldownUntil: string|null, canTrain: bool, reason: string|null}
 */
final class GetPetSkills
{
    public function __construct(
        private SkillRules $rules,
        private PetDecayCalculator $decay,
        private GetPetStatSnapshot $getAttributes,
        private GetNextPetReservation $reservations,
    ) {}

    /** @return array{serverNow: string, token: string, cooldownSeconds: int, skills: list<SkillView>} */
    public function handle(User $user, int $petId, string $locale): array
    {
        $pet = $user->pets()->with('skills')->findOrFail($petId);
        $at = now()->startOfSecond();
        $pet->advanceTo($at, $this->decay);
        $attributes = $this->getAttributes->handle($pet);
        $reservation = PetReservationRules::refusal(
            $this->reservations->handle($pet, $at),
            $at->addSeconds(SkillRules::LESSON_RESERVATION_SECONDS),
        );

        $learned = $pet->skills->keyBy('id');
        $skills = [];
        foreach (Skill::query()->orderBy('id')->get() as $skill) {
            $progress = $learned->get($skill->id)?->pivot;
            $level = $progress->level ?? 0;
            $lessons = $skill->levels;
            $availableLevels = $this->rules->valid($lessons) ? $lessons : [];
            if ((! $skill->is_active || $availableLevels === []) && $level === 0) {
                continue;
            }
            $levels = [];
            foreach ($availableLevels as $lesson) {
                $levels[] = [
                    'price' => $lesson['price'],
                    'requirements' => $this->rules->requiredValues($attributes, $lesson['requirements']),
                    'requirementPercentages' => $lesson['requirements'],
                ];
            }
            $currentRequirements = $levels[$level - 1]['requirements'] ?? [];
            $currentPercentages = $levels[$level - 1]['requirementPercentages'] ?? [];
            $next = $levels[$level] ?? null;
            $active = $this->rules->isActive($attributes, $lessons, $skill->is_active, $level, ! $pet->isActive());
            $reason = match (true) {
                $user->status !== PlayerStatus::Active => 'Your account is blocked.',
                $pet->retired_at !== null => 'Retired dogs cannot learn skills.',
                ! $pet->isActive() => 'This dog is no longer active.',
                ! $skill->is_active || $availableLevels === [] => 'This skill is unavailable.',
                $level >= SkillRules::MAX_LEVEL => 'Your dog has mastered all levels of this skill.',
                $pet->isBusy() => 'Finish your dog’s current activity before a skill lesson.',
                $reservation !== null => $reservation->message(),
                $progress?->cooldown_until?->greaterThan($at) === true => 'Wait for the cooldown between lessons for the same skill.',
                $next !== null && ! $this->rules->meets($attributes, $next['requirementPercentages']) => 'Raise your dog’s attributes to the lesson requirements.',
                $next !== null && $user->coins < $next['price'] => 'You do not have enough coins to pay the instructor.',
                default => null,
            };
            $skills[] = [
                'id' => $skill->id, 'code' => $skill->code,
                'name' => $skill->name[$locale] ?? $skill->name['en'] ?? $skill->code,
                'description' => $skill->description[$locale] ?? $skill->description['en'] ?? '',
                'level' => $level, 'active' => $active, 'activeRequirements' => $currentRequirements,
                'activeRequirementPercentages' => $currentPercentages,
                'levels' => $levels, 'cooldownUntil' => $progress?->cooldown_until?->toIso8601String(),
                'canTrain' => $reason === null && $next !== null, 'reason' => $reason,
            ];
        }

        return ['serverNow' => $at->toIso8601String(), 'token' => (string) Str::uuid(), 'cooldownSeconds' => SkillRules::COOLDOWN_SECONDS, 'skills' => $skills];
    }
}
