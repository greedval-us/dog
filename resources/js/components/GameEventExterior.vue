<script setup lang="ts">
import { useI18n } from '@/composables/useI18n';
import type { EventExterior } from '@/types/game-event';

defineProps<{ exterior: EventExterior; showPresentationEffects: boolean }>();
const { t, number } = useI18n();
</script>

<template>
    <div class="event-exterior">
        <h3>{{ t('Breed conformation') }}</h3>
        <p class="event-note">
            {{
                t(
                    'Exterior is inherited and cannot be trained: breed type, structure and movement. Care and handling help the dog show its qualities; even 100/100 does not guarantee a win.',
                )
            }}
        </p>
        <dl class="event-exterior-values">
            <div v-for="(value, key) in exterior" :key="key">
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
</template>
