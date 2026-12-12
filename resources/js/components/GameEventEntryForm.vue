<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check } from '@lucide/vue';
import { computed, ref } from 'vue';
import EventEntryClassification from '@/components/EventEntryClassification.vue';
import FormField from '@/components/FormField.vue';
import GameEventEntryRules from '@/components/GameEventEntryRules.vue';
import GameEventEquipmentPicker from '@/components/GameEventEquipmentPicker.vue';
import GameEventExterior from '@/components/GameEventExterior.vue';
import GameEventGroupCriteria from '@/components/GameEventGroupCriteria.vue';
import GameEventPreparation from '@/components/GameEventPreparation.vue';
import GameEventProgenyGroup from '@/components/GameEventProgenyGroup.vue';
import GameEventShowGroup from '@/components/GameEventShowGroup.vue';
import GameEventStagePlan from '@/components/GameEventStagePlan.vue';
import InputError from '@/components/InputError.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useGameEventEntry } from '@/composables/useGameEventEntry';
import { useI18n } from '@/composables/useI18n';
import type { GameEventEntryProps } from '@/types/game-event';

const props = defineProps<GameEventEntryProps>();
const { t, number } = useI18n();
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
    canSubmit,
    registrationOpen,
    withdrawn,
    editable,
    errors,
    insufficientFunds,
    shortfall,
    validEquipment,
    missingSlots,
    removedEquipment,
    warmupEquipment,
    missingOffspring,
    missingGroupMembers,
    applyStagePreset,
    toggleGear,
    submit,
    withdraw,
} = useGameEventEntry(props);
defineExpose({ pending });
const refreshingPreparation = ref(false);
const preparationUpdatedAt = ref(props.serverNow);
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
                <GameEventPreparation
                    v-if="selectedDog && editable && !groupRing"
                    :dog="selectedDog"
                    :max-consistency-bonus="event.maxConsistencyBonus"
                    :exhibition-class-label="selectedExhibitionClass?.label"
                    :classification-label="selectedEntryOption?.label"
                    :discipline="event.discipline"
                    :closes-at="event.closesAt"
                    :updated-at="preparationUpdatedAt"
                    :refreshing="refreshingPreparation"
                    :disabled="pending"
                    @refresh="refreshPreparation"
                />
                <GameEventExterior
                    v-if="selectedDog && event.discipline === 'conformation'"
                    :event="event"
                    :exterior="selectedDog.exterior"
                    :show-presentation-effects="showPresentationEffects"
                />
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
                    :limits="event.memberLimits!"
                    :invalid="editable && missingGroupMembers"
                    :disabled="!editable || pending"
                />
                <GameEventProgenyGroup
                    v-if="event.discipline === 'progeny' && selectedDog"
                    v-model="form.plan.offspring_ids"
                    :dog="selectedDog"
                    :system="
                        event.regulation?.format === 'progeny_ring'
                            ? event.regulation.system
                            : undefined
                    "
                    :limits="event.offspringLimits"
                    :invalid="editable && missingOffspring"
                    :disabled="!editable || pending"
                />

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
                <GameEventGroupCriteria
                    v-else
                    :event="event"
                    :group-ring="groupRing"
                />

                <GameEventEquipmentPicker
                    v-if="event.discipline !== 'progeny' && !groupRing"
                    :discipline="event.discipline"
                    :equipment="validEquipment"
                    :selected-ids="form.gear_ids"
                    :missing-slots="editable ? missingSlots : []"
                    :removed-equipment="editable && removedEquipment"
                    :modifier-cap="event.modifierCap"
                    :presentation-weight="event.presentationWeight"
                    :has-dog="Boolean(selectedDog)"
                    :disabled="!editable || pending"
                    :warmup-equipment="warmupEquipment"
                    :show-presentation-effects="showPresentationEffects"
                    :one-stage-odor-test="oneStageOdorTest"
                    @toggle="toggleGear"
                />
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
                        :disabled="!canSubmit"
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
