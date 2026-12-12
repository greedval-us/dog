<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight } from '@lucide/vue';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import { show } from '@/routes/game-events';
import type { GameEventFinal } from '@/types/game-event';

defineProps<{ finals: GameEventFinal[] }>();
const { t, number } = useI18n();
const { date, timezone } = useGameEventPresentation();
</script>

<template>
    <section class="calendar-finals" :aria-label="t('Show finals')">
        <h3>{{ t('Show finals') }}</h3>
        <ul class="calendar-final-list">
            <li v-for="final in finals" :key="final.id" class="calendar-final">
                <div class="calendar-final-heading">
                    <Link :href="show(final.id)" class="calendar-final-link">
                        {{ t(`events.discipline.${final.discipline}`) }}
                        <ChevronRight :size="15" aria-hidden="true" />
                    </Link>
                    <time :datetime="final.startsAt">{{
                        t('{date} {timezone}', {
                            date: date(final.startsAt),
                            timezone,
                        })
                    }}</time>
                    <span v-if="final.hasOwnEntry" class="calendar-final-own">{{
                        t('Your entry')
                    }}</span>
                </div>
                <p v-if="final.status === 'cancelled'" class="event-note">
                    {{ t('Final cancelled') }}
                </p>
                <p v-else-if="final.status === 'scheduled'" class="event-note">
                    {{ t('Teams will be listed after selection.') }}
                </p>
                <p v-else-if="!final.teams.length" class="event-note">
                    {{ t('No teams qualified for this final.') }}
                </p>
                <details
                    v-else
                    class="calendar-final-teams"
                    :open="final.teams.length === 1"
                >
                    <summary>
                        {{
                            t('Qualified teams ({count})', {
                                count: number(final.teams.length),
                            })
                        }}
                        <ChevronDown :size="15" aria-hidden="true" />
                    </summary>
                    <ul>
                        <li v-for="team in final.teams" :key="team.id">
                            <span>{{ team.members.join(', ') }}</span>
                            <small v-if="team.ownerName">{{
                                t('Entered by {player}', {
                                    player: team.ownerName,
                                })
                            }}</small>
                        </li>
                    </ul>
                </details>
            </li>
        </ul>
    </section>
</template>
