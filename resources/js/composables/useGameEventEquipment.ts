import { computed, ref, watch } from 'vue';
import type { ComputedRef } from 'vue';
import type {
    EventDog,
    EventEquipment,
    GameEventEntryProps,
} from '@/types/game-event';

export function useGameEventEquipment(
    props: GameEventEntryProps,
    form: { gear_ids: number[]; pet_id: number | null },
    selectedDog: ComputedRef<EventDog | undefined>,
    editable: ComputedRef<boolean>,
    pending: ComputedRef<boolean>,
) {
    const warmupEquipment = computed(
        () =>
            Boolean(props.event.regulation) &&
            props.event.discipline === 'agility',
    );
    const validEquipment = computed(() =>
        props.equipment.filter(
            (item) =>
                item.remainingUses > 0 &&
                item.disciplines.includes(props.event.discipline) &&
                (!warmupEquipment.value || item.phase === 'preparation') &&
                (!props.event.requiredGearSlots.includes(item.slot) ||
                    item.phase === 'performance') &&
                (!item.sizes.length ||
                    item.sizes.includes(selectedDog.value?.size ?? '')),
        ),
    );
    const missingSlots = computed(() =>
        props.event.requiredGearSlots.filter(
            (slot) =>
                !validEquipment.value.some(
                    (gear) =>
                        gear.slot === slot && form.gear_ids.includes(gear.id),
                ),
        ),
    );
    const missingKit = computed(() => missingSlots.value.length > 0);
    const removedEquipment = ref(false);
    watch(
        () => form.pet_id,
        () => {
            removedEquipment.value = false;
        },
    );
    watch(
        [validEquipment, () => form.gear_ids, editable],
        ([items, selected, canEdit]) => {
            if (!canEdit) return;
            const available = new Set(items.map((item) => item.id));
            const retained = selected.filter((id) => available.has(id));
            if (retained.length !== selected.length) {
                form.gear_ids = retained;
                removedEquipment.value = true;
            }
        },
        { immediate: true },
    );

    function toggleGear(item: EventEquipment) {
        if (!editable.value || pending.value) return;
        if (form.gear_ids.includes(item.id)) {
            form.gear_ids = form.gear_ids.filter((id) => id !== item.id);
            return;
        }
        const sameSlot = new Set(
            validEquipment.value
                .filter((gear) => gear.slot === item.slot)
                .map((gear) => gear.id),
        );
        form.gear_ids = [
            ...form.gear_ids.filter((id) => !sameSlot.has(id)),
            item.id,
        ];
    }
    return {
        validEquipment,
        missingSlots,
        missingKit,
        warmupEquipment,
        removedEquipment,
        toggleGear,
    };
}
