<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import EventEquipmentCard from '@/components/EventEquipmentCard.vue';
import HelpHint from '@/components/HelpHint.vue';
import { Button } from '@/components/ui/button';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import { index as shop } from '@/routes/shop';
import type { EventDiscipline, EventEquipment } from '@/types/game-event';

const props = defineProps<{
    discipline: EventDiscipline;
    equipment: EventEquipment[];
    selectedIds: number[];
    hasDog: boolean;
    disabled: boolean;
    warmupEquipment: boolean;
    showPresentationEffects: boolean;
    oneStageOdorTest: boolean;
}>();
const emit = defineEmits<{ toggle: [gear: EventEquipment] }>();
const { t } = useI18n();
const { modifierEffect } = useGameEventPresentation();

const selectedModifiers = computed(() => {
    const totals: Record<string, number> = {};
    for (const gear of props.equipment.filter((item) =>
        props.selectedIds.includes(item.id),
    )) {
        for (const [key, value] of Object.entries(gear.modifiers))
            totals[key] = (totals[key] ?? 0) + value;
    }
    return Object.entries(totals).map(
        ([key, value]) => [key, Math.max(-0.2, Math.min(0.2, value))] as const,
    );
});
</script>

<template>
    <div class="event-gear-heading">
        <div class="surface-heading-help">
            <h3>{{ t('Competition equipment') }}</h3>
            <HelpHint
                :text="
                    [
                        t(
                            'Choose one item per slot. The best fit depends on your dog and your plan.',
                        ),
                        t(
                            'One use is spent when registration closes. Each combined modifier is capped at 20%.',
                        ),
                    ].join(' ')
                "
            />
        </div>
        <Button as-child variant="outline" size="sm"
            ><Link :href="shop()">{{ t('Visit the shop') }}</Link></Button
        >
    </div>
    <p class="event-note">
        {{
            t(
                warmupEquipment
                    ? 'Equipment is removed before the agility course. The warm-up effect supports precision, pace, fatigue control and starting focus.'
                    : `events.equipmentRule.${discipline}`,
            )
        }}
    </p>
    <div
        v-if="selectedModifiers.length"
        class="event-gear-modifiers"
        :aria-label="
            t(warmupEquipment ? 'Warm-up effect' : 'Combined equipment effect')
        "
    >
        <span v-for="[key, value] in selectedModifiers" :key="key">{{
            modifierEffect(key, value, showPresentationEffects)
        }}</span>
        <HelpHint
            :text="
                t(
                    showPresentationEffects
                        ? 'Precision lowers base error risk in percentage points; focus adds starting focus points. Stamina reduces fatigue gained at each stage. Movement equipment changes only movement presentation within the 20-point presentation limit.'
                        : 'Precision lowers the base error risk in percentage points. Focus adds starting focus points. Pace affects time; stamina reduces fatigue gained at each stage.',
                )
            "
        />
    </div>
    <p
        v-if="discipline === 'conformation' && !showPresentationEffects"
        class="event-note"
    >
        {{
            t(
                'For conformation, focus and precision help judging; stamina limits fatigue. Pace equipment does not increase the final score.',
            )
        }}
    </p>
    <p v-if="oneStageOdorTest" class="event-note">
        {{
            t(
                'Stamina does not affect this one-stage odor test: there is no later stage for reduced fatigue to help.',
            )
        }}
    </p>
    <div v-if="equipment.length && hasDog" class="event-gear-list">
        <EventEquipmentCard
            v-for="gear in equipment"
            :key="gear.id"
            :gear="gear"
            :selected="selectedIds.includes(gear.id)"
            :movement-presentation="showPresentationEffects"
            :disabled="disabled"
            @toggle="emit('toggle', gear)"
        />
    </div>
    <p v-else class="event-note">
        {{
            t(
                'No compatible equipment in your inventory. Check the ammunition category in the shop.',
            )
        }}
    </p>
</template>
