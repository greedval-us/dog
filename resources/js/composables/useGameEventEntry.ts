import { useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import { useServerClock } from '@/composables/useServerClock';
import { useGameEventPolling } from '@/composables/useGameEventPolling';
import { entryWasWithdrawn, isGroupRing } from '@/lib/gameEventEntries';
import { register, update, cancel } from '@/routes/game-events';
import type {
    EventDecision,
    EventDog,
    EventEquipment,
    EventEntryOption,
    GameEventPlan,
    GameEventEntry,
    GameEventEntryProps,
} from '@/types/game-event';

const balancedStages: EventDecision[] = ['balanced', 'balanced', 'balanced'];
const classificationKeys = [
    'exhibition_class',
    'sport_class',
    'program',
    'test_type',
    'handler_category',
] as const;

export function useGameEventEntry(props: GameEventEntryProps) {
    const page = usePage();
    const groupRing = computed(() =>
        isGroupRing(props.event.regulation?.format),
    );
    const selectedMemberGroup = computed(() =>
        ['couple_ring', 'breeders_ring'].includes(
            props.event.regulation?.format ?? '',
        ),
    );
    function eventClassificationKeys(): readonly (typeof classificationKeys)[number][] {
        switch (props.event.discipline) {
            case 'conformation':
                return ['exhibition_class'];
            case 'agility':
                return ['sport_class'];
            case 'nosework':
                return props.event.regulation?.format === 'odor_test'
                    ? ['sport_class', 'program', 'test_type']
                    : ['sport_class', 'program'];
            case 'canicross':
                return ['sport_class', 'handler_category'];
            case 'progeny':
            case 'couple':
            case 'breeders':
                return [];
        }
    }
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
    const requestedOptionKey = props.selectedEntryOptionKey;
    function defaultEntryOption(dog: EventDog | undefined) {
        const options = dog?.entryOptions;
        return (
            options?.find(
                (option) =>
                    option.key === dog?.defaultEntryOption &&
                    option.eligible !== false,
            ) ?? options?.find((option) => option.eligible !== false)
        );
    }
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
    ): GameEventPlan => {
        const dog = props.dogs.find((dog) => dog.id === petId);
        const requestedOption =
            petId === requestedDog?.id
                ? dog?.entryOptions?.find(
                      (option) =>
                          option.key === requestedOptionKey &&
                          option.eligible !== false,
                  )
                : undefined;
        const classificationPlan =
            entry?.plan ??
            requestedOption?.plan ??
            defaultEntryOption(dog)?.plan;
        return {
            stages: [
                ...(selectedMemberGroup.value
                    ? (entry?.plan.stages ?? balancedStages)
                    : props.event.discipline === 'progeny'
                      ? balancedStages
                      : (entry?.plan.stages ??
                        (props.event.regulation
                            ? props.event.stages.map(() => 'balanced' as const)
                            : balancedStages))),
            ],
            ...(props.event.discipline === 'progeny'
                ? { offspring_ids: [...(entry?.plan.offspring_ids ?? [])] }
                : {}),
            ...(selectedMemberGroup.value
                ? { member_ids: [...(entry?.plan.member_ids ?? [])] }
                : {}),
            ...(props.event.regulation
                ? Object.fromEntries(
                      eventClassificationKeys().flatMap((key) =>
                          classificationPlan?.[key]
                              ? [[key, classificationPlan[key]]]
                              : [],
                      ),
                  )
                : props.event.discipline === 'conformation'
                  ? {
                        exhibition_class:
                            entry?.plan.exhibition_class ??
                            dog?.defaultClass ??
                            undefined,
                    }
                  : {}),
        };
    };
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
    useGameEventPolling(
        () => props.event.status,
        () => pending.value,
        () => ownEntry.value?.status,
    );
    const selectedDog = computed(() =>
        props.dogs.find((dog) => dog.id === form.pet_id),
    );
    const regulated = computed(() => Boolean(props.event.regulation));
    const entryOptions = computed(() => selectedDog.value?.entryOptions ?? []);
    const optionMatchesPlan = (option: EventEntryOption) =>
        eventClassificationKeys().every(
            (key) => option.plan[key] === form.plan[key],
        );
    const selectedEntryOption = computed(() =>
        entryOptions.value.find(optionMatchesPlan),
    );
    function selectEntryOption(key: string): void {
        const option = entryOptions.value.find((item) => item.key === key);
        if (!option || option.eligible === false) return;
        for (const key of classificationKeys) delete form.plan[key];
        for (const key of eventClassificationKeys()) {
            if (option.plan[key]) form.plan[key] = option.plan[key];
        }
    }
    const selectedEntryOptionKey = computed({
        get: () => selectedEntryOption.value?.key ?? '',
        set: selectEntryOption,
    });
    const missingEntryOption = computed(
        () =>
            regulated.value &&
            (!selectedEntryOption.value ||
                selectedEntryOption.value.eligible === false),
    );
    const selectedExhibitionClass = computed(() =>
        selectedDog.value?.availableClasses?.find(
            (item) => item.key === form.plan.exhibition_class,
        ),
    );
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
    const missingExhibitionClass = computed(
        () =>
            !regulated.value &&
            props.event.discipline === 'conformation' &&
            !selectedDog.value?.availableClasses.some(
                (item) => item.key === form.plan.exhibition_class,
            ),
    );
    watch(
        () => [form.pet_id, selectedDog.value?.availableClasses] as const,
        () => {
            if (
                regulated.value ||
                props.event.discipline !== 'conformation' ||
                !selectedDog.value
            )
                return;
            const classes = selectedDog.value?.availableClasses ?? [];
            if (
                !classes.some((item) => item.key === form.plan.exhibition_class)
            ) {
                form.plan.exhibition_class =
                    classes.find(
                        (item) => item.key === selectedDog.value?.defaultClass,
                    )?.key ?? classes[0]?.key;
            }
        },
        { immediate: true },
    );
    watch(
        [() => form.pet_id, entryOptions, regulated],
        () => {
            if (!regulated.value || !selectedDog.value) return;
            if (
                selectedEntryOption.value?.eligible !== false &&
                selectedEntryOption.value
            )
                return;
            if (
                ownEntry.value &&
                classificationKeys.some((key) => form.plan[key])
            )
                return;
            const preferred = defaultEntryOption(selectedDog.value);
            if (preferred) selectEntryOption(preferred.key);
            else for (const key of classificationKeys) delete form.plan[key];
        },
        { immediate: true },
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
        () =>
            props.event.status === 'scheduled' &&
            now.value >= Date.parse(props.event.opensAt) &&
            now.value < Date.parse(props.event.closesAt),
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
    const validEquipment = computed(() =>
        props.equipment.filter(
            (item) =>
                item.remainingUses > 0 &&
                item.disciplines.includes(props.event.discipline) &&
                (props.event.discipline !== 'agility' ||
                    item.phase === 'preparation') &&
                (props.event.discipline !== 'canicross' ||
                    !['body', 'line', 'handler'].includes(item.slot) ||
                    item.phase === 'performance') &&
                (!item.sizes.length ||
                    item.sizes.includes(selectedDog.value?.size ?? '')),
        ),
    );
    const missingKit = computed(
        () =>
            props.event.discipline === 'canicross' &&
            ['body', 'line', 'handler'].some(
                (slot) =>
                    !validEquipment.value.some(
                        (gear) =>
                            gear.slot === slot &&
                            form.gear_ids.includes(gear.id),
                    ),
            ),
    );
    const missingOffspring = computed(
        () =>
            props.event.discipline === 'progeny' &&
            ((form.plan.offspring_ids?.length ?? 0) < 3 ||
                (props.event.regulation?.format === 'progeny_ring' &&
                    form.plan.offspring_ids?.some(
                        (id) =>
                            selectedDog.value?.offspring.find(
                                (child) => child.id === id,
                            )?.eligible === false,
                    ))),
    );
    const missingGroupMembers = computed(() => {
        if (!selectedMemberGroup.value) return false;
        const ids = form.plan.member_ids ?? [];
        const couple = props.event.discipline === 'couple';
        return (
            ids.length < (couple ? 1 : 2) ||
            ids.length > (couple ? 1 : 4) ||
            new Set(ids).size !== ids.length ||
            ids.some(
                (id) =>
                    id === form.pet_id ||
                    selectedDog.value?.groupMembers?.find(
                        (member) => member.id === id,
                    )?.eligible !== true,
            )
        );
    });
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

    function toggleGear(item: EventEquipment) {
        if (!editable.value || pending.value) return;
        if (form.gear_ids.includes(item.id)) {
            form.gear_ids = form.gear_ids.filter((id) => id !== item.id);
            return;
        }
        const sameSlot = new Set(
            props.equipment
                .filter((gear) => gear.slot === item.slot)
                .map((gear) => gear.id),
        );
        form.gear_ids = [
            ...form.gear_ids.filter((id) => !sameSlot.has(id)),
            item.id,
        ];
    }
    function operationToken(): string {
        if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, (value) =>
            value.toString(16).padStart(2, '0'),
        ).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    }
    function submit() {
        if (
            !editable.value ||
            pending.value ||
            !form.pet_id ||
            insufficientFunds.value ||
            missingKit.value ||
            missingOffspring.value ||
            missingGroupMembers.value ||
            missingExhibitionClass.value ||
            missingEntryOption.value ||
            blockedDog.value
        )
            return;
        if (!form.token) form.token = operationToken();
        form.fee = props.event.fee;
        cancelForm.clearErrors();
        form.submit(
            ownEntry.value ? update(props.event.id) : register(props.event.id),
            {
                preserveScroll: true,
                onSuccess: () => {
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
    };
}
