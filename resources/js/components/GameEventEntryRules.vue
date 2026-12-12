<script setup lang="ts">
import { ChevronDown, Trophy } from '@lucide/vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { useI18n } from '@/composables/useI18n';
import { useGameEventTime } from '@/composables/useGameEventTime';
import type { EventTitle, GameEventDetail } from '@/types/game-event';

defineProps<{
    event: Pick<
        GameEventDetail,
        'discipline' | 'participationRules' | 'regulation' | 'offspringLimits'
    >;
    groupRing: boolean;
    selectedMemberGroup: boolean;
    titles?: EventTitle[];
}>();
const { t, number } = useI18n();
const { timezone } = useGameEventTime();
</script>

<template>
    <aside class="event-rules">
        <details class="event-explanation event-rules-disclosure">
            <summary>
                {{ t('Rules and judging')
                }}<ChevronDown :size="16" aria-hidden="true" />
            </summary>
            <SurfaceCard :title="t('Participation rules')">
                <p>
                    {{
                        t(
                            'A player may enter up to {limit} events per day ({timezone}) across all dogs and disciplines.',
                            {
                                timezone,
                                limit: number(
                                    event.participationRules.playerDailyLimit,
                                ),
                            },
                        )
                    }}
                </p>
                <p v-if="groupRing">
                    {{
                        t(
                            selectedMemberGroup
                                ? 'The individual ring and group contests count as one exhibition visit for daily limits and rest.'
                                : 'The individual ring and producer group count as one exhibition visit for daily limits and rest.',
                        )
                    }}
                </p>
                <p v-else-if="event.discipline === 'progeny'">
                    {{
                        t(
                            'Progeny judging does not count toward the dog’s physical event limit and does not require event rest. The player’s daily limit still applies.',
                        )
                    }}
                </p>
                <template v-else>
                    <p>
                        {{
                            t(
                                'A dog may enter up to {limit} physical competitions and exhibitions combined per day ({timezone}).',
                                {
                                    timezone,
                                    limit: number(
                                        event.participationRules.petDailyLimit,
                                    ),
                                },
                            )
                        }}
                    </p>
                    <p>
                        {{
                            t(
                                'Allow at least {hours} h from the previous event’s end until the next event’s registration closes, when preparation begins.',
                                {
                                    hours: number(
                                        event.participationRules.petRestHours,
                                    ),
                                },
                            )
                        }}
                    </p>
                </template>
            </SurfaceCard>
            <SurfaceCard :title="t('How judging works')"
                ><p>
                    {{
                        groupRing
                            ? t(
                                  'The judge compares breed type, uniformity and movement of the group in the ring. Past titles add no judging bonus.',
                              )
                            : t(
                                  `events.judging.${event.discipline}`,
                                  event.offspringLimits,
                              )
                    }}
                </p>
                <template v-if="event.regulation">
                    <p>
                        {{
                            t(
                                'Age, qualification and the event regulation determine the available classes. Placements, assessments, certificates and championship titles are recorded separately.',
                            )
                        }}
                    </p>
                    <p v-if="event.discipline === 'conformation'">
                        {{
                            t(
                                'Dogs are assessed by breed, sex and class. Up to four qualified dogs are placed in each class; certificates and best-dog comparisons have additional requirements.',
                            )
                        }}
                    </p>
                    <p v-else-if="event.regulation?.format === 'odor_test'">
                        {{
                            t(
                                'Each dog is assessed individually on the selected odor. Passing the test records a qualification.',
                            )
                        }}
                    </p>
                    <p v-else-if="!groupRing">
                        {{
                            t(
                                'Each class and category has one shared standing. A podium finish alone does not guarantee a certificate or a championship title.',
                            )
                        }}
                    </p>
                </template>
                <template v-else-if="event.discipline === 'conformation'">
                    <p>
                        {{
                            t(
                                'Dogs are judged separately by breed, age class and sex. Each category awards first, second and third place.',
                            )
                        }}
                    </p>
                    <p>
                        {{
                            t(
                                'Intermediate, Open and Veteran winners also compete for Best male, Best female and Best of breed. These awards do not grant extra coins.',
                            )
                        }}
                    </p>
                    <p>
                        {{
                            t(
                                'Age is checked at the event start. Titles stay with the dog after it changes class.',
                            )
                        }}
                    </p>
                </template>
                <p v-if="event.discipline !== 'progeny' && !groupRing">
                    {{
                        t(
                            'A title records an achievement. Experience helps in its own discipline, with a limited effect.',
                        )
                    }}
                </p></SurfaceCard
            >
            <SurfaceCard
                v-if="
                    titles?.length &&
                    event.discipline !== 'progeny' &&
                    !groupRing
                "
                :title="t('Dog titles')"
                ><ul class="event-title-list">
                    <li v-for="(title, titleIndex) in titles" :key="titleIndex">
                        <Trophy :size="17" aria-hidden="true" /><span
                            >{{ title.name
                            }}<small
                                >{{
                                    t(`events.discipline.${title.discipline}`)
                                }}
                                ·
                                {{
                                    t(`events.frequency.${title.frequency}`)
                                }}</small
                            ></span
                        >
                    </li>
                </ul></SurfaceCard
            >
        </details>
    </aside>
</template>
