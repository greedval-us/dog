<script setup lang="ts">
import { Check } from '@lucide/vue';
import ItemArtwork from '@/components/ItemArtwork.vue';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import type { EventEquipment } from '@/types/game-event';

defineProps<{
    gear: EventEquipment;
    selected: boolean;
    disabled: boolean;
    movementPresentation: boolean;
}>();
const emit = defineEmits<{ toggle: [] }>();
const { t, number } = useI18n();
const { gearDescription, phaseLabel, modifierEffect } =
    useGameEventPresentation();
</script>

<template>
    <button
        type="button"
        class="event-gear"
        :class="{ 'is-selected': selected }"
        :aria-pressed="selected"
        :disabled="disabled"
        @click="emit('toggle')"
    >
        <span class="event-gear-heading">
            <ItemArtwork
                class="item-thumbnail"
                category="ammunition"
                :src="gear.imageUrl"
                lazy
            />
            <span class="event-gear-identity">
                <strong>{{ gear.name }}</strong>
                <span class="event-gear-meta">
                    {{ t(`events.slot.${gear.slot}`) }} ·
                    {{ phaseLabel(gear.phase) }} ·
                    {{
                        t('Uses: {count}', {
                            count: number(gear.remainingUses),
                        })
                    }}
                </span>
            </span>
            <Check v-if="selected" :size="17" aria-hidden="true" />
        </span>
        <span
            v-if="gearDescription(gear)"
            :class="selected ? 'event-note' : 'sr-only'"
        >
            {{ gearDescription(gear) }}
        </span>
        <span class="event-gear-modifiers">
            <span v-for="(value, key) in gear.modifiers" :key="key">
                {{ modifierEffect(key, value, movementPresentation) }}
            </span>
        </span>
    </button>
</template>
