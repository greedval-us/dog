import { computed, watch } from 'vue';
import type { ComputedRef } from 'vue';
import {
    classificationKeys,
    defaultEntryOption,
    eventClassificationKeys,
} from '@/lib/gameEventPlan';
import type {
    EventDog,
    EventEntryOption,
    GameEventEntry,
    GameEventEntryProps,
    GameEventPlan,
} from '@/types/game-event';

export function useGameEventClassification(
    props: GameEventEntryProps,
    form: { pet_id: number | null; plan: GameEventPlan },
    selectedDog: ComputedRef<EventDog | undefined>,
    ownEntry: ComputedRef<GameEventEntry | null>,
) {
    const regulated = computed(() => Boolean(props.event.regulation));
    const entryOptions = computed(() => selectedDog.value?.entryOptions ?? []);
    const optionMatchesPlan = (option: EventEntryOption) =>
        eventClassificationKeys(props.event).every(
            (key) => option.plan[key] === form.plan[key],
        );
    const selectedEntryOption = computed(() =>
        entryOptions.value.find(optionMatchesPlan),
    );
    function selectEntryOption(key: string): void {
        const option = entryOptions.value.find((item) => item.key === key);
        if (!option || option.eligible === false) return;
        for (const key of classificationKeys) delete form.plan[key];
        for (const key of eventClassificationKeys(props.event)) {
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

    return {
        regulated,
        entryOptions,
        selectedEntryOption,
        selectedEntryOptionKey,
        missingEntryOption,
        selectedExhibitionClass,
        missingExhibitionClass,
    };
}
