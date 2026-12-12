<script setup lang="ts">
import DogCompetitionCredentials from '@/components/DogCompetitionCredentials.vue';
import { useI18n } from '@/composables/useI18n';
import type { EventDog, GameEventSummary } from '@/types/game-event';

defineProps<{
    dog: EventDog;
    system?: 'rkf' | 'fci';
    limits: GameEventSummary['offspringLimits'];
    invalid: boolean;
    disabled: boolean;
}>();
const selectedIds = defineModel<number[]>({ default: () => [] });
const { t, number } = useI18n();
</script>

<template>
    <fieldset class="event-offspring" :disabled="disabled">
        <legend>
            {{
                t(
                    system
                        ? 'Parent + {min}–{max} direct offspring'
                        : 'Choose {min}–{max} direct offspring',
                    limits,
                )
            }}
        </legend>
        <template v-if="system">
            <p class="event-note">
                {{
                    t(
                        'All members must be entered individually in the linked show. Admission follows the individual ring; old titles do not replace today’s assessment.',
                    )
                }}
            </p>
            <p class="event-note">
                {{
                    t(
                        system === 'rkf'
                            ? 'RKF: Very good or higher for every member. Baby and Puppy cannot enter.'
                            : 'FCI: Compulsory individual classes in this show are required for every member.',
                    )
                }}
            </p>
            <p
                v-if="dog.progenyEligibility?.reason"
                class="event-note"
                role="status"
            >
                {{ dog.progenyEligibility.reason }}
            </p>
            <p
                v-else-if="
                    dog.progenyEligibility?.gradeLabel ||
                    dog.progenyEligibility?.grade
                "
                class="event-note"
            >
                {{ dog.name }} ·
                {{
                    dog.progenyEligibility.gradeLabel ??
                    dog.progenyEligibility.grade
                }}
            </p>
            <p v-else class="event-note">
                {{ t('Admission follows the individual ring') }}
            </p>
        </template>
        <p v-else class="event-note">
            {{
                t(
                    'Titles of offspring matter in the progeny competition, alongside breed type and consistency.',
                )
            }}
        </p>
        <label
            v-for="offspring in dog.offspring"
            :key="offspring.id"
            class="event-offspring-choice"
        >
            <input
                v-model="selectedIds"
                type="checkbox"
                :value="offspring.id"
                :disabled="
                    !selectedIds.includes(offspring.id) &&
                    (selectedIds.length >= limits.max ||
                        (system && offspring.eligible === false))
                "
            />
            <span>
                {{ offspring.name }}
                <small v-if="system">{{
                    offspring.reason ??
                    offspring.gradeLabel ??
                    offspring.grade ??
                    t('Admission follows the individual ring')
                }}</small>
                <template v-else>
                    <small>{{
                        t('Titles: {count}', {
                            count: number(offspring.titlesCount),
                        })
                    }}</small>
                    <DogCompetitionCredentials :exterior="offspring.exterior" />
                </template>
            </span>
        </label>
        <p class="event-note">
            {{
                t('Selected offspring: {count} of {min}–{max}', {
                    ...limits,
                    count: number(selectedIds.length),
                })
            }}
        </p>
        <template v-if="system">
            <p class="event-note">
                {{
                    t(
                        'Individual show equipment is reused. No second item use or separate group tactic is needed.',
                    )
                }}
            </p>
            <p class="event-note">
                {{
                    t(
                        'Every member must be healthy and available for the group ring. Care and calm presentation still affect the result.',
                    )
                }}
            </p>
        </template>
        <p v-if="dog.offspring.length < limits.min" class="event-note">
            {{
                t(
                    'This dog needs at least {min} direct offspring for this class.',
                    limits,
                )
            }}
        </p>
        <p v-else-if="invalid" class="event-note" role="status">
            {{
                t(
                    system &&
                        selectedIds.length >= limits.min &&
                        selectedIds.length <= limits.max
                        ? 'Remove ineligible members and select {min}–{max} admitted offspring.'
                        : 'Select {min}–{max} direct offspring before entering.',
                    limits,
                )
            }}
        </p>
    </fieldset>
</template>
