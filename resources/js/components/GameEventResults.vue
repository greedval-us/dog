<script setup lang="ts">
import { Trophy } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import EventAwardList from '@/components/EventAwardList.vue';
import EventResultAssessment from '@/components/EventResultAssessment.vue';
import GameEventReplay from '@/components/GameEventReplay.vue';
import GameEventStandings from '@/components/GameEventStandings.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { useI18n } from '@/composables/useI18n';
import {
    entryWasWithdrawn,
    isExhibition,
    isGroupRing,
} from '@/lib/gameEventEntries';
import type { GameEventDetail, GameEventEntry } from '@/types/game-event';

const props = defineProps<{
    event: GameEventDetail;
    entry: GameEventEntry | null;
}>();
const { t, number } = useI18n();
const groupRing = computed(() => isGroupRing(props.event.regulation?.format));
const isShow = computed(() => isExhibition(props.event.discipline));
const scoredResult = computed(
    () =>
        isShow.value ||
        (Boolean(props.event.regulation) &&
            props.event.discipline === 'nosework'),
);
const replayId = ref<number | null>(
    props.entry?.result ? props.entry.id : null,
);
const replay = computed(
    () =>
        props.event.entries.find((entry) => entry.id === replayId.value) ??
        (props.entry?.id === replayId.value ? props.entry : null),
);
const replayCard = useTemplateRef('replayCard');

async function selectReplay(entryId: number): Promise<void> {
    replayId.value = entryId;
    await nextTick();
    replayCard.value?.focusHeading();
}

watch(
    () => props.entry?.result,
    (result) => {
        if (result && props.entry) replayId.value = props.entry.id;
    },
);
</script>

<template>
    <div class="event-outcomes">
        <SurfaceCard
            v-if="entry?.result"
            class="event-own-result"
            :title="t('Your result')"
        >
            <div class="event-own-result-heading">
                <Trophy :size="25" aria-hidden="true" />
                <strong>{{ entry.name }}</strong>
                <span v-if="entryWasWithdrawn(entry)">{{
                    t('Withdrawn')
                }}</span>
                <span v-else-if="entry.result.eliminated">{{
                    t('Eliminated')
                }}</span>
                <span v-else-if="entry.rank !== null">{{
                    t('Place {rank}', { rank: number(entry.rank) })
                }}</span>
                <span v-if="entry.prize > 0" class="event-badge">{{
                    t('{amount} coins', { amount: number(entry.prize) })
                }}</span>
            </div>
            <p v-if="entry.divisionLabel" class="event-note">
                {{ entry.divisionLabel }}
            </p>
            <EventResultAssessment
                v-if="!entryWasWithdrawn(entry)"
                :assessment="entry.result.assessment"
                :standings="entry.result.standings"
                :ring="groupRing"
            />
            <EventAwardList :awards="entry.awards" />
        </SurfaceCard>
        <GameEventStandings
            :event="event"
            :entry="entry"
            :group-ring="groupRing"
            :scored-result="scoredResult"
            @select-replay="selectReplay"
        />
        <GameEventReplay
            v-if="replay?.result"
            ref="replayCard"
            :event="event"
            :replay="replay"
            :own-result="replay.id === entry?.id"
            :group-ring="groupRing"
            :is-show="isShow"
            :scored-result="scoredResult"
        />
    </div>
</template>
