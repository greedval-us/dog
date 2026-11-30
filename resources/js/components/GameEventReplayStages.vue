<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import type { GameEventDetail, GameEventEntry } from '@/types/game-event';

defineProps<{
    event: Pick<GameEventDetail, 'discipline' | 'regulation' | 'stages'>;
    stages: NonNullable<GameEventEntry['result']>['stages'];
    isShow: boolean;
    showTactics: boolean;
}>();
const { t, number } = useI18n();
const { decimal, stageLabel, optionLabel } = useGameEventPresentation();
</script>

<template>
    <ol class="event-replay-stages">
        <li v-for="(stage, stageIndex) in stages" :key="stage.key">
            <span class="event-replay-number">{{
                number(stageIndex + 1)
            }}</span>
            <div class="event-replay-body">
                <h3>
                    {{
                        event.regulation
                            ? (event.stages.find(
                                  (item) => item.key === stage.key,
                              )?.label ?? stageLabel(stage.key))
                            : stageLabel(stage.key)
                    }}
                </h3>
                <strong v-if="showTactics">{{
                    optionLabel(event.discipline, stage.key, stage.decision)
                }}</strong>
                <p>{{ t(stage.reason) }}</p>
                <p v-if="stage.timedOut" class="event-note">
                    {{ t('Search timed out') }}
                </p>
                <details
                    v-if="stage.factors && showTactics"
                    class="event-explanation event-stage-factors"
                >
                    <summary>
                        {{ t('Stage factors')
                        }}<ChevronDown :size="16" aria-hidden="true" />
                    </summary>
                    <dl class="event-replay-metrics">
                        <div>
                            <dt>{{ t('Stage quality') }}</dt>
                            <dd>
                                {{ decimal(stage.factors.quality) }}
                            </dd>
                        </div>
                        <div>
                            <dt>{{ t('Error risk') }}</dt>
                            <dd>
                                {{
                                    decimal(stage.factors.mistakeChance * 100)
                                }}%
                            </dd>
                        </div>
                        <div
                            v-if="stage.factors.consistencyBonus !== undefined"
                        >
                            <dt>
                                {{ t('Experience risk reduction') }}
                            </dt>
                            <dd>
                                {{
                                    t('{value} pp', {
                                        value: decimal(
                                            stage.factors.consistencyBonus *
                                                100,
                                        ),
                                    })
                                }}
                            </dd>
                        </div>
                        <div>
                            <dt>{{ t('Starting focus') }}</dt>
                            <dd>
                                {{ decimal(stage.factors.startFocus) }}
                            </dd>
                        </div>
                        <div>
                            <dt>{{ t('Starting fatigue') }}</dt>
                            <dd>
                                {{ decimal(stage.factors.startFatigue) }}
                            </dd>
                        </div>
                        <template v-if="stage.factors.exterior !== null">
                            <div>
                                <dt>
                                    {{ t('Exterior contribution') }}
                                </dt>
                                <dd>
                                    {{
                                        decimal(
                                            stage.factors.exteriorContribution,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt>
                                    {{ t('Presentation contribution') }}
                                </dt>
                                <dd>
                                    {{
                                        decimal(
                                            stage.factors
                                                .presentationContribution,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div
                                v-if="
                                    stage.factors.presentationMultiplier !==
                                    undefined
                                "
                            >
                                <dt>
                                    {{ t('Presentation multiplier') }}
                                </dt>
                                <dd>
                                    ×
                                    {{
                                        decimal(
                                            stage.factors
                                                .presentationMultiplier,
                                        )
                                    }}
                                </dd>
                            </div>
                        </template>
                    </dl>
                    <p class="event-note">
                        {{
                            t(
                                'Error risk describes the stage calculation, not the chance of winning. Random mistakes and the other dogs also affect placement.',
                            )
                        }}
                    </p>
                </details>
                <dl class="event-replay-metrics">
                    <div v-if="!isShow">
                        <dt>{{ t('Time') }}</dt>
                        <dd>
                            {{
                                t('{time} seconds', {
                                    time: decimal(stage.time),
                                })
                            }}
                        </dd>
                    </div>
                    <div v-if="stage.timeLimit !== undefined">
                        <dt>{{ t('Time limit') }}</dt>
                        <dd>
                            {{
                                t('{time} seconds', {
                                    time: decimal(stage.timeLimit),
                                })
                            }}
                        </dd>
                    </div>
                    <div v-if="showTactics">
                        <dt>{{ t('Penalties') }}</dt>
                        <dd>{{ number(stage.penalties) }}</dd>
                    </div>
                    <div>
                        <dt>{{ t('Score') }}</dt>
                        <dd>{{ decimal(stage.score) }}</dd>
                    </div>
                    <div v-if="showTactics">
                        <dt>
                            {{
                                t(
                                    stage.conditionTiming === 'before'
                                        ? 'Fatigue before stage'
                                        : 'Fatigue',
                                )
                            }}
                        </dt>
                        <dd>{{ decimal(stage.fatigue) }}</dd>
                    </div>
                    <div v-if="showTactics">
                        <dt>
                            {{
                                t(
                                    stage.conditionTiming === 'before'
                                        ? 'Focus before stage'
                                        : 'Focus',
                                )
                            }}
                        </dt>
                        <dd>{{ decimal(stage.focus) }}</dd>
                    </div>
                </dl>
            </div>
        </li>
    </ol>
</template>
