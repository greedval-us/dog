<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { computed, ref } from 'vue';
import DogCompetitionCredentials from '@/components/DogCompetitionCredentials.vue';
import EventEntryClassification from '@/components/EventEntryClassification.vue';
import FormField from '@/components/FormField.vue';
import GameEventEntryRules from '@/components/GameEventEntryRules.vue';
import GameEventEquipmentPicker from '@/components/GameEventEquipmentPicker.vue';
import GameEventPreparation from '@/components/GameEventPreparation.vue';
import GameEventProgenyGroup from '@/components/GameEventProgenyGroup.vue';
import GameEventShowGroup from '@/components/GameEventShowGroup.vue';
import GameEventStagePlan from '@/components/GameEventStagePlan.vue';
import InputError from '@/components/InputError.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useGameEventEntry } from '@/composables/useGameEventEntry';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import type { GameEventEntryProps } from '@/types/game-event';

const props = defineProps<GameEventEntryProps>();
const { t, number } = useI18n();
const { stageLabel } = useGameEventPresentation();
const {
    ownEntry,
    multipleOwnedShow,
    groupRing,
    selectedMemberGroup,
    form,
    cancelForm,
    errorPanel,
    now,
    pending,
    selectedDog,
    selectedExhibitionClass,
    regulated,
    entryOptions,
    selectedEntryOption,
    selectedEntryOptionKey,
    missingEntryOption,
    registrationOpen,
    withdrawn,
    editable,
    errors,
    insufficientFunds,
    shortfall,
    validEquipment,
    missingKit,
    missingOffspring,
    missingGroupMembers,
    missingExhibitionClass,
    blockedDog,
    applyStagePreset,
    toggleGear,
    submit,
    withdraw,
} = useGameEventEntry(props);
const refreshingPreparation = ref(false);
const preparationUpdatedAt = ref(props.serverNow);
const warmupEquipment = computed(
    () => regulated.value && props.event.discipline === 'agility',
);
const showPresentationEffects = computed(
    () =>
        regulated.value &&
        props.event.discipline === 'conformation' &&
        (ownEntry.value?.result
            ? ownEntry.value.result.stages.some(
                  (stage) =>
                      stage.factors?.presentationMultiplier !== undefined,
              )
            : props.event.calculationVersion >= 3),
);
const oneStageOdorTest = computed(
    () =>
        props.event.regulation?.format === 'odor_test' &&
        props.event.stages.length === 1,
);
const progenyRing = computed(
    () => props.event.regulation?.format === 'progeny_ring',
);
function refreshPreparation() {
    if (refreshingPreparation.value || pending.value) return;
    router.reload({
        only: ['dogs', 'equipment', 'serverNow'],
        onStart: () => {
            refreshingPreparation.value = true;
        },
        onSuccess: () => {
            preparationUpdatedAt.value = props.serverNow;
        },
        onFinish: () => {
            refreshingPreparation.value = false;
        },
    });
}
</script>

<template>
    <div class="event-layout">
        <SurfaceCard
            :title="t(ownEntry ? 'Your entry' : 'Prepare your entry')"
            class="event-preparation"
        >
            <p
                v-if="ownEntry && event.status === 'completed' && !withdrawn"
                class="event-success"
                role="status"
            >
                <Check :size="18" aria-hidden="true" />{{
                    t(
                        groupRing
                            ? 'The group ring is complete. See breed selection and final results below.'
                            : event.discipline === 'progeny'
                              ? 'Evaluation completed. See the scores for the selected offspring below.'
                              : 'Performance completed. Open the replay below to see every stage.',
                    )
                }}
            </p>
            <p v-else-if="!editable" class="event-note" role="status">
                {{
                    t(
                        withdrawn
                            ? 'Your entry was withdrawn and the fee refunded. You cannot enter this event again.'
                            : event.status === 'cancelled'
                              ? 'This event has been cancelled.'
                              : now < Date.parse(event.opensAt)
                                ? 'Registration has not opened yet.'
                                : 'Registration is closed. Saved plans are ready for the start.',
                    )
                }}
            </p>
            <p v-if="withdrawn && ownEntry?.result?.reason" class="event-note">
                {{ ownEntry.result.reason }}
            </p>
            <form class="event-entry-form" @submit.prevent="submit">
                <FormField
                    id="event-dog"
                    :label="t('Dog')"
                    :error="form.errors.pet_id"
                    v-slot="{ field }"
                >
                    <select
                        v-bind="field"
                        v-model="form.pet_id"
                        class="events-select"
                        :disabled="
                            (!editable &&
                                !(multipleOwnedShow && registrationOpen)) ||
                            pending ||
                            (Boolean(ownEntry) && !multipleOwnedShow)
                        "
                    >
                        <option :value="null" disabled>
                            {{ t('Choose a dog') }}
                        </option>
                        <option
                            v-for="dog in dogs"
                            :key="dog.id"
                            :value="dog.id"
                            :disabled="
                                !dog.isActive && dog.id !== ownEntry?.petId
                            "
                        >
                            {{ dog.name }} · {{ dog.breed
                            }}{{
                                dog.isBusy
                                    ? ` · ${t('Busy')}`
                                    : !dog.isActive
                                      ? ` · ${t('Archived dog')}`
                                      : ''
                            }}
                        </option>
                    </select>
                </FormField>
                <EventEntryClassification
                    v-if="selectedDog"
                    v-model="selectedEntryOptionKey"
                    v-model:exhibition-class="form.plan.exhibition_class"
                    :dog="selectedDog"
                    :discipline="event.discipline"
                    :regulated="regulated"
                    :one-stage-odor-test="oneStageOdorTest"
                    :search-time-limit="selectedEntryOption?.timeLimitSeconds"
                    :options="entryOptions"
                    :disabled="!editable || pending"
                    :error="
                        form.errors['plan.exhibition_class'] ??
                        (regulated
                            ? (form.errors['plan.sport_class'] ??
                              form.errors['plan.program'] ??
                              form.errors['plan.test_type'] ??
                              form.errors['plan.handler_category'])
                            : undefined)
                    "
                />
                <p v-if="!dogs.length" class="event-note">
                    {{ t('You need a dog to enter this event.') }}
                </p>
                <p
                    v-if="editable && missingKit"
                    class="event-note"
                    role="status"
                >
                    {{
                        t(
                            'Canicross requires a pulling harness, tugline and handler belt. Select all three before entering.',
                        )
                    }}
                </p>
                <GameEventPreparation
                    v-if="selectedDog && editable && !groupRing"
                    :dog="selectedDog"
                    :exhibition-class-label="selectedExhibitionClass?.label"
                    :classification-label="selectedEntryOption?.label"
                    :discipline="event.discipline"
                    :closes-at="event.closesAt"
                    :updated-at="preparationUpdatedAt"
                    :refreshing="refreshingPreparation"
                    :disabled="pending"
                    @refresh="refreshPreparation"
                />
                <div
                    v-if="selectedDog && event.discipline === 'conformation'"
                    class="event-exterior"
                >
                    <h3>{{ t('Breed conformation') }}</h3>
                    <p class="event-note">
                        {{
                            t(
                                'Exterior is inherited and cannot be trained: breed type, structure and movement. Care and handling help the dog show its qualities; even 100/100 does not guarantee a win.',
                            )
                        }}
                    </p>
                    <dl class="event-exterior-values">
                        <div
                            v-for="(value, key) in selectedDog.exterior"
                            :key="key"
                        >
                            <dt>{{ t(`events.exterior.${key}`) }}</dt>
                            <dd>{{ number(value) }} / 100</dd>
                        </div>
                    </dl>
                    <p class="event-note">
                        {{
                            t(
                                showPresentationEffects
                                    ? 'Game judging keeps presentation to at most 20 points out of 100. Calm handling lowers risk; expressive handling strengthens presentation with more risk. Movement equipment affects only the movement stage’s presentation, never inherited exterior.'
                                    : 'Exterior contributes 80%; presentation contributes 20%. Cleanliness, health and focus support presentation.',
                            )
                        }}
                    </p>
                </div>
                <GameEventShowGroup
                    v-if="
                        selectedMemberGroup &&
                        selectedDog &&
                        (event.discipline === 'couple' ||
                            event.discipline === 'breeders')
                    "
                    v-model="form.plan.member_ids"
                    :dog="selectedDog"
                    :discipline="event.discipline"
                    :system="event.regulation!.system"
                    :disabled="!editable || pending"
                />
                <GameEventProgenyGroup
                    v-if="progenyRing && selectedDog"
                    v-model="form.plan.offspring_ids"
                    :dog="selectedDog"
                    :system="event.regulation!.system"
                    :disabled="!editable || pending"
                />
                <fieldset
                    v-else-if="event.discipline === 'progeny' && selectedDog"
                    class="event-offspring"
                    :disabled="!editable || pending"
                >
                    <legend>{{ t('Choose 3–5 direct offspring') }}</legend>
                    <p class="event-note">
                        {{
                            t(
                                'Titles of offspring matter in the progeny competition, alongside breed type and consistency.',
                            )
                        }}
                    </p>
                    <label
                        v-for="offspring in selectedDog.offspring"
                        :key="offspring.id"
                        class="event-offspring-choice"
                        ><input
                            v-model="form.plan.offspring_ids"
                            type="checkbox"
                            :value="offspring.id"
                            :disabled="
                                !form.plan.offspring_ids?.includes(
                                    offspring.id,
                                ) && (form.plan.offspring_ids?.length ?? 0) >= 5
                            " /><span
                            >{{ offspring.name
                            }}<small>{{
                                t('Titles: {count}', {
                                    count: number(offspring.titlesCount),
                                })
                            }}</small
                            ><DogCompetitionCredentials
                                :exterior="offspring.exterior" /></span
                    ></label>
                    <p
                        v-if="selectedDog.offspring.length < 3"
                        class="event-note"
                    >
                        {{
                            t(
                                'This dog needs at least three direct offspring for this class.',
                            )
                        }}
                    </p>
                </fieldset>

                <GameEventStagePlan
                    v-if="event.discipline !== 'progeny' && !groupRing"
                    :event="event"
                    :preparation-stages="selectedDog?.preparation?.stages"
                    :decisions="form.plan.stages"
                    :editable="editable"
                    :pending="pending"
                    :show-presentation-effects="showPresentationEffects"
                    @change-decision="
                        (index, choice) => (form.plan.stages[index] = choice)
                    "
                    @preset="applyStagePreset"
                />
                <section v-else-if="groupRing" class="event-exterior">
                    <h3>{{ t('Judging criteria') }}</h3>
                    <p class="event-note">
                        {{
                            t(
                                'The judge compares breed type, uniformity and movement of the group in the ring. Past titles add no judging bonus.',
                            )
                        }}
                    </p>
                    <p class="event-note">
                        {{
                            t(
                                'The best group of each breed reaches the final. Places 1–3 and coin prizes are awarded in the final only; this contest does not award CAC or CACIB.',
                            )
                        }}
                    </p>
                </section>
                <section v-else class="event-exterior">
                    <h3>{{ t('Judging criteria') }}</h3>
                    <p class="event-note">
                        {{
                            t(
                                'This documentary evaluation is a game adaptation of progeny groups. Real RKF/FCI progeny competitions take place in the ring.',
                            )
                        }}
                    </p>
                    <p class="event-note">
                        {{
                            t(
                                'This is a documentary evaluation of the offspring group you select. Breed type, consistency and their earned titles determine the result; the parent does not run a course.',
                            )
                        }}
                    </p>
                    <ol class="event-title-list">
                        <li v-for="stage in event.stages" :key="stage.key">
                            <span
                                ><strong>{{
                                    event.regulation
                                        ? stage.label
                                        : stageLabel(stage.key)
                                }}</strong
                                ><small>{{
                                    t(`events.progenyCriterion.${stage.key}`)
                                }}</small></span
                            >
                        </li>
                    </ol>
                </section>

                <GameEventEquipmentPicker
                    v-if="event.discipline !== 'progeny' && !groupRing"
                    :discipline="event.discipline"
                    :equipment="validEquipment"
                    :selected-ids="form.gear_ids"
                    :has-dog="Boolean(selectedDog)"
                    :disabled="!editable || pending"
                    :warmup-equipment="warmupEquipment"
                    :show-presentation-effects="showPresentationEffects"
                    :one-stage-odor-test="oneStageOdorTest"
                    @toggle="toggleGear"
                />
                <p v-if="editable && missingOffspring" class="event-note">
                    {{
                        t(
                            progenyRing &&
                                (form.plan.offspring_ids?.length ?? 0) >= 3
                                ? 'Remove ineligible members and select 3–5 admitted offspring.'
                                : 'Select at least three direct offspring before entering.',
                        )
                    }}
                </p>
                <p v-if="editable && missingGroupMembers" class="event-note">
                    {{
                        t(
                            event.discipline === 'couple'
                                ? 'Remove ineligible members and select one admitted partner of the opposite sex.'
                                : 'Remove ineligible members and select 2–4 admitted companions from the same breeder or kennel.',
                        )
                    }}
                </p>
                <p v-if="editable && insufficientFunds" class="event-note">
                    {{
                        t('You need {amount} more coins.', {
                            amount: number(shortfall),
                        })
                    }}
                </p>
                <div
                    v-if="errors.length"
                    ref="errorPanel"
                    tabindex="-1"
                    class="event-errors"
                    role="alert"
                >
                    <InputError
                        v-for="error in errors"
                        :key="error"
                        :message="error"
                    />
                </div>
                <p
                    v-if="form.recentlySuccessful"
                    class="event-success"
                    role="status"
                >
                    {{
                        t(
                            selectedMemberGroup
                                ? 'Your group has been saved.'
                                : event.discipline === 'progeny'
                                  ? 'Your offspring group has been saved.'
                                  : 'Your performance plan has been saved.',
                        )
                    }}
                </p>
                <div v-if="editable" class="event-form-actions">
                    <Button
                        type="submit"
                        :disabled="
                            pending ||
                            !form.pet_id ||
                            insufficientFunds ||
                            missingKit ||
                            missingOffspring ||
                            missingGroupMembers ||
                            missingExhibitionClass ||
                            missingEntryOption ||
                            blockedDog
                        "
                        :aria-busy="form.processing"
                        >{{
                            form.processing
                                ? t('Saving…')
                                : ownEntry
                                  ? t(
                                        selectedMemberGroup
                                            ? 'Save group'
                                            : event.discipline === 'progeny'
                                              ? 'Save offspring group'
                                              : 'Save performance plan',
                                    )
                                  : t('Enter for {amount} coins', {
                                        amount: number(event.fee),
                                    })
                        }}</Button
                    >
                    <Button
                        v-if="ownEntry"
                        type="button"
                        variant="outline"
                        :disabled="pending"
                        :aria-busy="cancelForm.processing"
                        @click="withdraw"
                        >{{
                            cancelForm.processing
                                ? t('Cancelling…')
                                : t('Withdraw and refund entry fee')
                        }}</Button
                    >
                </div>
                <p v-if="editable" class="event-note">
                    {{
                        t(
                            'You can change the plan or withdraw with a full refund until registration closes.',
                        )
                    }}
                </p>
            </form>
        </SurfaceCard>
        <GameEventEntryRules
            :event="event"
            :group-ring="groupRing"
            :selected-member-group="selectedMemberGroup"
            :titles="selectedDog?.titles"
        />
    </div>
</template>
