<script setup lang="ts">
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import type { GameEventDetail } from '@/types/game-event';

defineProps<{
    event: Pick<GameEventDetail, 'stages' | 'regulation'>;
    groupRing: boolean;
}>();
const { t } = useI18n();
const { stageLabel } = useGameEventPresentation();
</script>

<template>
    <section class="event-exterior">
        <h3>{{ t('Judging criteria') }}</h3>
        <template v-if="groupRing">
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
        </template>
        <template v-else>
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
        </template>
    </section>
</template>
