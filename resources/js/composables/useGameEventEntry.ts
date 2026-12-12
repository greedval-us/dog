import { useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useGameEventClassification } from '@/composables/useGameEventClassification';
import { useGameEventEquipment } from '@/composables/useGameEventEquipment';
import { useServerClock } from '@/composables/useServerClock';
import {
    entryWasWithdrawn,
    invalidGroupSelection,
    invalidOffspringSelection,
    isGroupRing,
    isMemberGroupRing,
    registrationPhase,
} from '@/lib/gameEventEntries';
import { createEventPlan } from '@/lib/gameEventPlan';
import { operationToken } from '@/lib/operationToken';
import { register, update, cancel } from '@/routes/game-events';
import type {
    EventDecision,
    GameEventPlan,
    GameEventEntry,
    GameEventEntryProps,
} from '@/types/game-event';

export function useGameEventEntry(props: GameEventEntryProps) {
    const page = usePage();
    const groupRing = computed(() =>
        isGroupRing(props.event.regulation?.format),
    );
    const selectedMemberGroup = computed(() =>
        isMemberGroupRing(props.event.regulation?.format),
    );
    const requestedDog = props.dogs.find(
        (dog) => dog.id === props.selectedPetId && dog.isActive,
    );
    const firstDogId =
        requestedDog?.id ??
        props.dogs.find(
            (dog) =>
                dog.isActive &&
                !dog.preparation?.blockingReasons.length &&
                (!props.event.regulation ||
                    props.event.discipline === 'progeny' ||
                    groupRing.value ||
                    dog.entryOptions?.some(
                        (option) => option.eligible !== false,
                    )),
        )?.id ??
        props.dogs.find((dog) => dog.isActive)?.id ??
        null;
    const multipleOwnedShow = computed(
        () =>
            (props.event.discipline === 'conformation' || groupRing.value) &&
            Boolean(props.event.regulation) &&
            props.ownEntries !== undefined,
    );
    const initialEntry =
        multipleOwnedShow.value &&
        requestedDog &&
        ((props.ownEntries?.length ?? 0) > 1 || selectedMemberGroup.value)
            ? (props.ownEntries?.find(
                  (entry) => entry.petId === requestedDog.id,
              ) ?? null)
            : props.entry;
    const entryPlan = (
        entry: GameEventEntry | null,
        petId = entry?.petId ?? firstDogId,
    ): GameEventPlan =>
        createEventPlan(
            props.event,
            entry,
            props.dogs.find((dog) => dog.id === petId),
            petId === requestedDog?.id
                ? props.selectedEntryOptionKey
                : undefined,
        );
    const entryGearIds = (entry: GameEventEntry | null) =>
        props.event.discipline === 'progeny' || groupRing.value
            ? []
            : [...(entry?.gearIds ?? [])];
    const form = useForm({
        pet_id: initialEntry?.petId ?? firstDogId ?? null,
        fee: props.event.fee,
        plan: entryPlan(initialEntry),
        gear_ids: entryGearIds(initialEntry),
        token: '',
    });
    const ownEntry = computed(() =>
        multipleOwnedShow.value
            ? (props.ownEntries?.find((entry) => entry.petId === form.pet_id) ??
              null)
            : props.entry,
    );
    const cancelForm = useForm({ token: '', pet_id: null as number | null });
    const errorPanel = ref<HTMLElement | null>(null);
    const { now } = useServerClock(() => props.serverNow, 10_000);
    const pending = computed(() => form.processing || cancelForm.processing);
    const selectedDog = computed(() =>
        props.dogs.find((dog) => dog.id === form.pet_id),
    );
    const {
        regulated,
        entryOptions,
        selectedEntryOption,
        selectedEntryOptionKey,
        missingEntryOption,
        selectedExhibitionClass,
        missingExhibitionClass,
    } = useGameEventClassification(props, form, selectedDog, ownEntry);
    const blockedDog = computed(() =>
        Boolean(
            selectedDog.value &&
            (!selectedDog.value.isActive ||
                (props.event.regulation?.format === 'progeny_ring' &&
                    selectedDog.value.progenyEligibility?.eligible === false) ||
                (selectedMemberGroup.value &&
                    selectedDog.value.groupEligibility?.eligible === false) ||
                selectedDog.value.preparation?.blockingReasons.length),
        ),
    );
    watch([() => props.event.stages, regulated], () => {
        if (
            !regulated.value ||
            ownEntry.value ||
            props.event.discipline === 'progeny' ||
            groupRing.value
        )
            return;
        form.plan.stages = props.event.stages.map(
            (_, index) => form.plan.stages[index] ?? 'balanced',
        );
    });
    const registrationOpen = computed(
        () => registrationPhase(props.event, now.value) === 'open',
    );
    const withdrawn = computed(() => entryWasWithdrawn(ownEntry.value));
    const editable = computed(
        () =>
            !withdrawn.value &&
            registrationOpen.value &&
            (props.event.canRegister || Boolean(ownEntry.value)),
    );
    const errors = computed(() => [
        ...Object.values(form.errors),
        ...Object.values(cancelForm.errors),
    ]);
    const shortfall = computed(
        () => props.event.fee - Number(page.props.auth.user.coins),
    );
    const insufficientFunds = computed(
        () => !ownEntry.value && shortfall.value > 0,
    );
    const equipment = useGameEventEquipment(
        props,
        form,
        selectedDog,
        editable,
        pending,
    );
    const missingOffspring = computed(() =>
        invalidOffspringSelection(
            props.event,
            selectedDog.value,
            form.plan.offspring_ids,
        ),
    );
    const missingGroupMembers = computed(() =>
        invalidGroupSelection(
            props.event,
            selectedDog.value,
            form.plan.member_ids,
        ),
    );
    function applyStagePreset(stages: EventDecision[]): void {
        if (!editable.value || pending.value || !stages.length) return;
        form.plan.stages = regulated.value
            ? props.event.stages.map(
                  (_, index) =>
                      stages[
                          Math.round(
                              (index * (stages.length - 1)) /
                                  Math.max(1, props.event.stages.length - 1),
                          )
                      ],
              )
            : [...stages];
    }
    watch(
        () => ownEntry.value?.id,
        () => {
            const entry = ownEntry.value;
            if (!entry) {
                if (multipleOwnedShow.value) {
                    form.plan = entryPlan(null, form.pet_id);
                    form.gear_ids = [];
                    form.token = '';
                    form.clearErrors();
                }
                return;
            }
            form.pet_id = entry.petId;
            form.plan = entryPlan(entry);
            form.gear_ids = entryGearIds(entry);
        },
    );
    watch(
        () => form.pet_id,
        () => {
            if (multipleOwnedShow.value) {
                form.token = '';
                form.clearErrors();
                cancelForm.clearErrors();
                if (!ownEntry.value) form.plan = entryPlan(null, form.pet_id);
            }
            if (!ownEntry.value) {
                form.gear_ids = [];
                if (props.event.discipline === 'progeny')
                    form.plan.offspring_ids = [];
                if (selectedMemberGroup.value) form.plan.member_ids = [];
            }
        },
    );

    const canSubmit = computed(
        () =>
            editable.value &&
            !pending.value &&
            Boolean(form.pet_id) &&
            !insufficientFunds.value &&
            !equipment.missingKit.value &&
            !missingOffspring.value &&
            !missingGroupMembers.value &&
            !missingExhibitionClass.value &&
            !missingEntryOption.value &&
            !blockedDog.value,
    );
    function submit() {
        if (!canSubmit.value) return;
        if (!form.token) form.token = operationToken();
        form.fee = props.event.fee;
        cancelForm.clearErrors();
        form.submit(
            ownEntry.value ? update(props.event.id) : register(props.event.id),
            {
                preserveScroll: true,
                onSuccess: () => {
                    equipment.removedEquipment.value = false;
                    form.token = '';
                },
                onError: () => nextTick(() => errorPanel.value?.focus()),
            },
        );
    }
    function withdraw() {
        if (!editable.value || pending.value || !ownEntry.value) return;
        if (!cancelForm.token) cancelForm.token = operationToken();
        cancelForm.pet_id = ownEntry.value.petId;
        form.clearErrors();
        cancelForm.submit(cancel(props.event.id), {
            preserveScroll: true,
            onSuccess: () => {
                cancelForm.token = '';
            },
            onError: () => nextTick(() => errorPanel.value?.focus()),
        });
    }

    return {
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
        ...equipment,
        missingOffspring,
        missingGroupMembers,
        missingExhibitionClass,
        blockedDog,
        applyStagePreset,
        canSubmit,
        submit,
        withdraw,
    };
}
