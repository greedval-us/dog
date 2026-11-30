<script setup lang="ts">
import HelpHint from '@/components/HelpHint.vue';
import { Button } from '@/components/ui/button';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import type {
    EventDecision,
    EventPreparation,
    GameEventDetail,
} from '@/types/game-event';

const props = defineProps<{
    event: Pick<GameEventDetail, 'discipline' | 'regulation' | 'stages'>;
    preparationStages?: EventPreparation['stages'];
    decisions: readonly EventDecision[];
    editable: boolean;
    pending: boolean;
    showPresentationEffects: boolean;
}>();
const emit = defineEmits<{
    changeDecision: [index: number, choice: EventDecision];
    preset: [decisions: EventDecision[]];
}>();
const { t, number } = useI18n();
const { stageLabel, optionLabel } = useGameEventPresentation();
const choices = ['careful', 'balanced', 'bold'] as const;

const statLabels: Record<string, string> = {
    speed: 'Speed',
    agility: 'Agility',
    endurance: 'Endurance',
    strength: 'Strength',
    obedience: 'Obedience',
    intelligence: 'Intelligence',
};
function stageWeights(key: string): string {
    const stage = props.preparationStages?.find((stage) => stage.key === key);
    return stage
        ? Object.entries(stage.weights)
              .map(
                  ([stat, weight]) =>
                      `${t(statLabels[stat] ?? stat)} ${number(Math.round(weight * 100))}%`,
              )
              .join(' · ')
        : '';
}
</script>

<template>
    <div class="event-plan-heading surface-heading-help">
        <h3>{{ t('Your performance plan') }}</h3>
        <HelpHint
            :text="
                t(
                    'Each stage affects the next. A bold start can cost focus or stamina later.',
                )
            "
        />
    </div>
    <div
        v-if="editable"
        class="event-plan-presets"
        :aria-label="t('Plan presets')"
    >
        <Button
            type="button"
            variant="outline"
            size="sm"
            :disabled="pending"
            @click="emit('preset', ['careful', 'careful', 'careful'])"
            >{{ t('Steady throughout') }}</Button
        >
        <Button
            type="button"
            variant="outline"
            size="sm"
            :disabled="pending"
            @click="emit('preset', ['balanced', 'balanced', 'balanced'])"
            >{{ t('Balanced throughout') }}</Button
        >
        <Button
            type="button"
            variant="outline"
            size="sm"
            :disabled="pending"
            @click="emit('preset', ['careful', 'balanced', 'bold'])"
            >{{ t('Save for the finish') }}</Button
        >
    </div>
    <fieldset
        v-for="(stage, stageIndex) in event.stages"
        :key="stage.key"
        class="event-stage"
        :disabled="!editable || pending"
    >
        <legend>
            <span>{{ number(stageIndex + 1) }}</span
            >{{ event.regulation ? stage.label : stageLabel(stage.key) }}
        </legend>
        <p v-if="stageWeights(stage.key)" class="event-stage-weights">
            {{
                t(
                    event.discipline === 'conformation'
                        ? 'Error control: {weights}'
                        : 'Quality inputs: {weights}',
                    { weights: stageWeights(stage.key) },
                )
            }}
        </p>
        <div class="event-tactics">
            <label
                v-for="choice in choices"
                :key="choice"
                class="event-tactic"
                :class="{
                    'is-selected': decisions[stageIndex] === choice,
                }"
            >
                <input
                    type="radio"
                    :name="`event-stage-${stageIndex}`"
                    :value="choice"
                    :checked="decisions[stageIndex] === choice"
                    @change="emit('changeDecision', stageIndex, choice)"
                />
                <strong>{{
                    optionLabel(event.discipline, stage.key, choice)
                }}</strong>
            </label>
        </div>
        <p class="event-tactic-effect">
            {{
                t(
                    showPresentationEffects
                        ? `events.showTactic.${decisions[stageIndex]}`
                        : `events.tactic.${event.discipline}.${decisions[stageIndex]}`,
                )
            }}
        </p>
    </fieldset>
</template>
