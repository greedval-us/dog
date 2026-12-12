<script setup lang="ts">
import { ChevronDown, PawPrint } from '@lucide/vue';
import { computed, useTemplateRef } from 'vue';
import EventResultAssessment from '@/components/EventResultAssessment.vue';
import GameEventReplayStages from '@/components/GameEventReplayStages.vue';
import HelpHint from '@/components/HelpHint.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import { entryWasWithdrawn } from '@/lib/gameEventEntries';
import type { GameEventDetail, GameEventEntry } from '@/types/game-event';

const props = defineProps<{
    event: Pick<GameEventDetail, 'discipline' | 'regulation' | 'stages'>;
    replay: GameEventEntry;
    ownResult: boolean;
    groupRing: boolean;
    isShow: boolean;
    scoredResult: boolean;
}>();
const { t, number } = useI18n();
const { decimal, modifierEffect } = useGameEventPresentation();
const warmupEquipment = computed(
    () =>
        Boolean(props.event.regulation) && props.event.discipline === 'agility',
);
const showPresentationEffects = computed(
    () =>
        props.event.discipline === 'conformation' &&
        Boolean(props.event.regulation) &&
        Boolean(
            props.replay.result?.stages.some(
                (stage) => stage.factors?.presentationMultiplier !== undefined,
            ),
        ),
);
const oneStageOdorTest = computed(
    () =>
        props.event.regulation?.format === 'odor_test' &&
        props.replay?.result?.stages.length === 1,
);
const showTactics = computed(
    () => props.event.discipline !== 'progeny' && !props.groupRing,
);
const replayWithdrawn = computed(() => entryWasWithdrawn(props.replay));
const replayHeading = useTemplateRef<HTMLHeadingElement>('replayHeading');
const replayTitle = computed(() =>
    t(
        replayWithdrawn.value
            ? 'Entry withdrawn — {name}'
            : props.groupRing
              ? 'Group ring — {name}'
              : props.event.discipline === 'progeny'
                ? 'Progeny evaluation — {name}'
                : 'Performance replay — {name}',
        { name: props.replay.name },
    ),
);

function focusHeading(): void {
    replayHeading.value?.focus({ preventScroll: true });
    replayHeading.value?.scrollIntoView({
        behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
            ? 'instant'
            : 'smooth',
        block: 'center',
    });
}

defineExpose({ focusHeading });
</script>

<template>
    <SurfaceCard v-if="replay.result" class="event-replay">
        <template #header>
            <h2 ref="replayHeading" data-slot="card-title" tabindex="-1">
                {{ replayTitle }}
            </h2>
        </template>
        <p v-if="replayWithdrawn && replay.result.reason" class="event-note">
            {{ replay.result.reason }}
        </p>
        <EventResultAssessment
            v-if="!replayWithdrawn && !ownResult"
            :assessment="replay.result.assessment"
            :standings="replay.result.standings"
            :ring="groupRing"
        />
        <div
            v-else-if="!replayWithdrawn"
            class="surface-heading-help event-replay-intro"
        >
            <span>{{ t('What shaped the result') }}</span>
            <HelpHint
                :text="
                    t(
                        groupRing
                            ? 'The saved protocol shows the members, breed selection and final ring result.'
                            : event.discipline === 'progeny'
                              ? 'The evaluation shows how the selected offspring scored against each judging criterion.'
                              : 'The replay shows your saved decisions, mistakes and recorded condition for each stage.',
                    )
                "
            />
        </div>
        <p
            v-if="
                event.discipline === 'progeny' && !groupRing && !replayWithdrawn
            "
            class="event-note"
        >
            {{
                t(
                    'This documentary evaluation is a game adaptation of progeny groups. Real RKF/FCI progeny competitions take place in the ring.',
                )
            }}
        </p>
        <section v-if="groupRing && !replayWithdrawn" class="event-exterior">
            <h3>{{ t('Members in the ring') }}</h3>
            <ul class="event-title-list">
                <li
                    v-for="member in replay.result.members ?? []"
                    :key="member.id"
                >
                    <span
                        ><strong>{{ member.name }}</strong
                        ><small>{{
                            member.gradeLabel ?? member.grade
                        }}</small></span
                    >
                </li>
            </ul>
            <p class="event-note">
                {{
                    t(
                        'The best group of each breed reaches the final. Places 1–3 and coin prizes are awarded in the final only; this contest does not award CAC or CACIB.',
                    )
                }}
            </p>
        </section>
        <div
            v-if="!replayWithdrawn && replay.result.preparation && showTactics"
            class="event-result-preparation"
        >
            <p class="event-note">
                {{
                    t(
                        'Condition recorded when registration closed; later care does not change this result.',
                    )
                }}
            </p>
            <dl class="event-readiness-metrics">
                <div>
                    <dt>{{ t('Care effect on quality') }}</dt>
                    <dd>
                        ×
                        {{ decimal(replay.result.preparation.careMultiplier) }}
                    </dd>
                </div>
                <div>
                    <dt>{{ t('Starting focus') }}</dt>
                    <dd>
                        {{ decimal(replay.result.preparation.initialFocus) }}
                        / 100
                    </dd>
                </div>
                <div>
                    <dt>{{ t('Starting fatigue') }}</dt>
                    <dd>
                        {{ decimal(replay.result.preparation.initialFatigue) }}
                        / 100
                    </dd>
                </div>
                <div
                    v-if="
                        replay.result.preparation.careerExperience !== undefined
                    "
                >
                    <dt>{{ t('Discipline experience') }}</dt>
                    <dd>
                        {{ number(replay.result.preparation.careerExperience) }}
                    </dd>
                </div>
                <div
                    v-if="
                        replay.result.preparation.consistencyBonus !== undefined
                    "
                >
                    <dt>{{ t('Experience risk reduction') }}</dt>
                    <dd>
                        {{
                            t('{value} pp', {
                                value: decimal(
                                    replay.result.preparation.consistencyBonus *
                                        100,
                                ),
                            })
                        }}
                    </dd>
                </div>
            </dl>
            <p
                v-if="replay.result.preparation.maxConsistencyBonus"
                class="event-note"
            >
                {{
                    t(
                        'Experience in this discipline lowers the base error risk by up to {limit} percentage points.',
                        {
                            limit: number(
                                replay.result.preparation.maxConsistencyBonus *
                                    100,
                            ),
                        },
                    )
                }}
            </p>
            <details class="event-explanation">
                <summary>
                    {{
                        t(
                            warmupEquipment
                                ? 'Recorded warm-up effect'
                                : 'Recorded equipment effect',
                        )
                    }}<ChevronDown :size="16" aria-hidden="true" />
                </summary>
                <div class="event-gear-modifiers">
                    <span
                        v-for="(value, key) in replay.result.preparation
                            .modifiers"
                        :key="key"
                        >{{
                            modifierEffect(key, value, showPresentationEffects)
                        }}</span
                    >
                </div>
                <p class="event-note">
                    {{
                        t(
                            showPresentationEffects
                                ? 'Precision lowers base error risk in percentage points; focus adds starting focus points. Stamina reduces fatigue gained at each stage. Movement equipment changes only movement presentation within the 20-point presentation limit.'
                                : 'Precision lowers the base error risk in percentage points. Focus adds starting focus points. Pace affects time; stamina reduces fatigue gained at each stage.',
                        )
                    }}
                </p>
                <p v-if="warmupEquipment" class="event-note">
                    {{
                        t(
                            'Equipment is removed before the agility course. The warm-up effect supports precision, pace, fatigue control and starting focus.',
                        )
                    }}
                </p>
                <p
                    v-if="
                        event.discipline === 'conformation' &&
                        !showPresentationEffects
                    "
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
            </details>
        </div>
        <GameEventReplayStages
            v-if="!replayWithdrawn && replay.result.stages.length"
            :event="event"
            :stages="replay.result.stages"
            :is-show="isShow"
            :show-tactics="showTactics"
        />
        <div class="event-replay-total">
            <PawPrint :size="18" aria-hidden="true" />{{
                replayWithdrawn
                    ? t('Withdrawn')
                    : replay.result.eliminated
                      ? t('Eliminated')
                      : scoredResult
                        ? t('Final score: {score}', {
                              score: decimal(replay.result.score),
                          })
                        : t('Final result: {time} s · {count} penalties', {
                              time: decimal(replay.result.time),
                              count: number(replay.result.penalties),
                          })
            }}
        </div>
    </SurfaceCard>
</template>
