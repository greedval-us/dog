<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import EventAwardList from '@/components/EventAwardList.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import { entryWasWithdrawn, groupEventEntries } from '@/lib/gameEventEntries';
import { show as eventShow } from '@/routes/game-events';
import { show as dogProfile } from '@/routes/pets';
import type { GameEventDetail, GameEventEntry } from '@/types/game-event';

const props = defineProps<{
    event: GameEventDetail;
    entry: GameEventEntry | null;
    groupRing: boolean;
    scoredResult: boolean;
}>();
const emit = defineEmits<{ selectReplay: [entryId: number] }>();
const { t, number } = useI18n();
const { decimal } = useGameEventPresentation();
const entriesByDivision = computed(() =>
    groupEventEntries(props.event.entries),
);
const divisionLabel = (division: string, entries: GameEventEntry[]) => {
    if (entries[0]?.divisionLabel) return entries[0].divisionLabel;
    const [tier, group] = division.split(':');
    return [
        t(`events.division.${tier}`),
        group && !group.startsWith('breed-')
            ? t(`events.division.${group}`)
            : null,
    ]
        .filter(Boolean)
        .join(' · ');
};

function replayActionLabel(participant: GameEventEntry): string {
    return t(
        entryWasWithdrawn(participant)
            ? 'View withdrawal reason'
            : props.groupRing
              ? 'View group ring'
              : props.event.discipline === 'progeny'
                ? 'View evaluation'
                : 'View replay',
    );
}
</script>

<template>
    <SurfaceCard
        :title="t(event.status === 'completed' ? 'Results' : 'Participants')"
        class="event-results"
    >
        <nav
            v-if="event.divisions?.length"
            class="event-division-tabs"
            :aria-label="t('Competition divisions')"
        >
            <Link
                v-for="division in event.divisions"
                :key="division.key"
                :href="
                    eventShow(event.id, {
                        query: {
                            division: division.key,
                            ...((event.discipline === 'conformation' ||
                                groupRing) &&
                            entry?.petId
                                ? { pet: entry.petId }
                                : {}),
                        },
                    })
                "
                :only="['event', 'entry', 'ownEntries', 'serverNow']"
                preserve-scroll
                preserve-state
                :aria-current="
                    division.key === event.activeDivision ? 'page' : undefined
                "
                :class="{
                    'is-active': division.key === event.activeDivision,
                }"
                >{{ division.label
                }}<small>{{
                    t('Entries: {count}', {
                        count: number(division.entryCount),
                    })
                }}</small></Link
            >
        </nav>
        <p v-if="!event.entries.length" class="event-note">
            {{ t('No entries yet.') }}
        </p>
        <section
            v-for="[division, entries] in entriesByDivision"
            :key="division"
            class="event-division"
        >
            <h3>
                {{
                    t('Division: {name}', {
                        name: divisionLabel(division, entries),
                    })
                }}
            </h3>
            <div class="event-table-scroll">
                <table class="event-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ t('Place') }}</th>
                            <th scope="col">{{ t('Dog') }}</th>
                            <th scope="col">{{ t('Result') }}</th>
                            <th scope="col">{{ t('Reward') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="participant in entries"
                            :key="participant.id"
                            :class="{
                                'is-own': participant.id === entry?.id,
                            }"
                        >
                            <td>
                                {{
                                    participant.rank === null
                                        ? '—'
                                        : number(participant.rank)
                                }}
                            </td>
                            <td>
                                <Link
                                    v-if="participant.petId"
                                    :href="dogProfile(participant.petId)"
                                    class="text-link"
                                    >{{ participant.name }}</Link
                                ><strong v-else>{{ participant.name }}</strong
                                ><small
                                    >{{ participant.ownerName
                                    }}{{
                                        participant.id === entry?.id
                                            ? ` · ${t('Your dog')}`
                                            : ''
                                    }}</small
                                >
                                <EventAwardList :awards="participant.awards" />
                            </td>
                            <td>
                                <template v-if="participant.result"
                                    ><span
                                        v-if="entryWasWithdrawn(participant)"
                                        >{{ t('Withdrawn') }}</span
                                    ><span
                                        v-else-if="
                                            participant.result.eliminated
                                        "
                                        >{{ t('Eliminated') }}</span
                                    ><template v-else
                                        ><span
                                            v-if="participant.result.assessment"
                                            >{{
                                                participant.result.assessment
                                                    .label
                                            }}</span
                                        ><span v-if="scoredResult">{{
                                            t('Score: {score}', {
                                                score: decimal(
                                                    participant.result.score,
                                                ),
                                            })
                                        }}</span
                                        ><span v-else>{{
                                            t('{time} s · {count} penalties', {
                                                time: decimal(
                                                    participant.result.time,
                                                ),
                                                count: number(
                                                    participant.result
                                                        .penalties,
                                                ),
                                            })
                                        }}</span></template
                                    ><Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        :aria-label="
                                            replayActionLabel(participant) +
                                            ': ' +
                                            participant.name
                                        "
                                        @click="
                                            emit('selectReplay', participant.id)
                                        "
                                        >{{
                                            replayActionLabel(participant)
                                        }}</Button
                                    ></template
                                ><span v-else>{{ t('Awaiting start') }}</span>
                            </td>
                            <td>
                                {{
                                    participant.prize > 0
                                        ? t('{amount} coins', {
                                              amount: number(participant.prize),
                                          })
                                        : '—'
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </SurfaceCard>
</template>
