<?php

namespace App\Modules\Pets\Queries;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\PetTitle;
use App\Models\User;
use App\Modules\Pets\Calculators\PetDecayCalculator;
use App\Modules\Pets\Calculators\RegulatedEventRules;
use App\Modules\Pets\DTO\EventRegulationData;
use App\Modules\Pets\DTO\PetTitleData;
use App\Modules\Pets\Enums\ExhibitionClass;
use App\Modules\Pets\Enums\GameEventDiscipline;
use Illuminate\Database\Eloquent\Relations\Relation;

final class GetGameEventRegistrationDogs
{
    public function __construct(
        private PetDecayCalculator $decay,
        private RegulatedEventRules $regulatedRules,
        private GetPetEventProfile $profiles,
        private GetGameEventParticipation $participation,
        private GetEventPreparation $preparation,
        private GetRegistrationGroups $groups,
    ) {}

    /** @return list<array<string, mixed>> */
    public function handle(User $user, string $locale, ?GameEvent $event = null): array
    {
        $showTitles = $event === null || (! $event->isGroupRing() && ! $event->isDocumentary());
        $pets = $user->pets()->with([
            'dog', 'skills', 'sportRecords',
            'titles' => static fn (Relation $titles) => $showTitles
                ? $titles->select(['id', 'pet_id', 'kind', 'code', 'discipline', 'frequency', 'awarded_at', 'class_key', 'rank', 'details'])
                : $titles->where('kind', 'championship')->select(['id', 'pet_id', 'kind', 'code']),
        ])->withExists('activeDiseaseEpisodes')->orderBy('id')->get();
        $ids = array_values($pets->map(fn (Pet $pet): int => $pet->id)->all());
        $participations = $event === null ? [] : $this->participation->entries($user->id, $ids, [$event]);
        $groups = $this->groups->handle($user, $event, $pets, $locale);
        $at = now();

        return array_values($pets->map(function (Pet $pet) use ($locale, $event, $user, $participations, $groups, $showTitles, $at): array {
            $pet->advanceTo($at, $this->decay);
            $ageMonths = $pet->ageMonthsAt($event->starts_at ?? $at);
            $classes = $event?->discipline === GameEventDiscipline::Conformation->value ? ExhibitionClass::availableAt($ageMonths) : [];
            $profile = $this->profiles->forRegistration($pet);
            $entryOptions = $event !== null && $event->isRegulated()
                ? $this->regulatedRules->entryOptions($event->discipline, $event->regulation(), $profile, $ageMonths) : [];
            $eligibleOptions = array_values(array_filter($entryOptions, fn (array $option): bool => $option['eligible']));

            return [
                'id' => $pet->id, 'name' => $pet->name, 'breed' => $pet->dog->localizedName($locale), 'size' => $pet->size->value,
                'isActive' => $pet->isActive(), 'isBusy' => $pet->isBusy(), 'exterior' => $pet->exterior,
                'titles' => $showTitles ? $pet->titles->map(fn (PetTitle $title): array => PetTitleData::summary($title, $locale))->values()->all() : [],
                'ageMonths' => $ageMonths,
                'availableClasses' => array_map(fn (ExhibitionClass $class): array => ['key' => $class->value, 'label' => __('events.classes.'.$class->value, [], $locale)], $classes),
                'defaultClass' => $classes[0]->value ?? null,
                'entryOptions' => array_map(fn (array $option): array => EventRegulationData::option($option, $locale, $pet->dog), $entryOptions),
                'defaultEntryOption' => $eligibleOptions[0]['key'] ?? null,
                'profile' => ['heightCm' => $profile['height_cm'], 'heightCategory' => $profile['height_category']],
                'preparation' => $event === null ? null : $this->preparation->handle(
                    $pet, $event, $locale, $this->participation->reason($user->id, $pet->id, $event, $participations),
                    $eligibleOptions[0]['categoryKey'] ?? null,
                ),
                'offspring' => [],
                ...($groups[$pet->id] ?? []),
            ];
        })->all());
    }
}
