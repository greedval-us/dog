<script setup lang="ts">
import QuestHintSlot from '@/components/QuestHintSlot.vue';
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { CalendarDays, ChevronDown, LoaderCircle } from '@lucide/vue';
import { useDocumentVisibility } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import CursorPagination from '@/components/CursorPagination.vue';
import EventCalendarEntry from '@/components/EventCalendarEntry.vue';
import FormField from '@/components/FormField.vue';
import Heading from '@/components/Heading.vue';
import HelpHint from '@/components/HelpHint.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { useI18n } from '@/composables/useI18n';
import { useGameEventTime } from '@/composables/useGameEventTime';
import { useDeadlineRefresh } from '@/composables/useDeadlineRefresh';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import { registrationPhase } from '@/lib/gameEventEntries';
import { index } from '@/routes/game-events';
import type {
    EventDiscipline,
    GameEventFilters,
    GameEventSummary,
} from '@/types/game-event';

const props = defineProps<{
    events: GameEventSummary[];
    openEventPreviews?: GameEventSummary[];
    filters?: GameEventFilters;
    serverNow?: string;
    calendarRefreshing?: boolean;
    nextCursor?: string | null;
    previousCursor?: string | null;
}>();
const { t, number } = useI18n();
const { timezone } = useGameEventTime();
const loading = ref(false);
const frequency = ref(props.filters?.frequency ?? '');
const kind = ref(props.filters?.kind ?? '');
const mine = computed(() => props.filters?.mine ?? false);

function hasPendingFinals(event: GameEventSummary) {
    return event.finals?.some(
        (final) => final.status === 'scheduled' || final.status === 'locked',
    );
}

function priority(event: GameEventSummary) {
    if (
        mine.value &&
        (event.status === 'completed' || event.status === 'locked') &&
        event.finals?.some(
            (final) =>
                final.hasOwnEntry &&
                (final.status === 'scheduled' || final.status === 'locked'),
        )
    )
        return -2;
    if (
        hasPendingFinals(event) &&
        event.status !== 'cancelled' &&
        (event.status === 'completed' ||
            Date.parse(event.startsAt) <= now.value)
    )
        return -1;
    if (
        event.canRegister &&
        registrationPhase(event, calendarTime.value) === 'open'
    )
        return 0;
    if (
        event.status === 'scheduled' ||
        event.status === 'locked' ||
        hasPendingFinals(event)
    )
        return 1;
    return 2;
}

const calendarEvents = computed(() => {
    const calendar = new Map(props.events.map((event) => [event.id, event]));
    for (const preview of props.openEventPreviews ?? []) {
        calendar.set(preview.id, preview);
    }
    return [...calendar.values()];
});
const groups = computed(() => {
    const byDiscipline = new Map<EventDiscipline, GameEventSummary[]>();
    const ordered = [...calendarEvents.value].sort(
        (first, second) => priority(first) - priority(second),
    );
    for (const event of ordered) {
        const entries = byDiscipline.get(event.discipline);
        if (entries) entries.push(event);
        else byDiscipline.set(event.discipline, [event]);
    }
    return [...byDiscipline].map(([discipline, [next, ...rest]]) => ({
        discipline,
        next,
        rest,
    }));
});

const showsWithPendingFinals = computed(() =>
    calendarEvents.value.filter(hasPendingFinals),
);
const visibility = useDocumentVisibility();
const calendarProps = [
    'events',
    'openEventPreviews',
    'nextCursor',
    'previousCursor',
    'serverNow',
    'calendarRefreshing',
];
const deadlines = computed(() => {
    const loadedAt = Date.parse(props.serverNow ?? '');
    return calendarEvents.value
        .filter((event) => event.status === 'scheduled')
        .flatMap((event) => [event.opensAt, event.closesAt])
        .filter((time) => Date.parse(time) > loadedAt)
        .sort((first, second) => Date.parse(second) - Date.parse(first));
});
const { now } = useDeadlineRefresh(
    () =>
        deadlines.value.length || showsWithPendingFinals.value.length
            ? (props.serverNow ?? '')
            : '',
    () => deadlines.value,
    calendarProps,
    () => loading.value || visibility.value !== 'visible',
);
const calendarTime = computed(() => {
    const boundary = deadlines.value.find(
        (time) => Date.parse(time) <= now.value,
    );
    const timestamp = boundary ?? props.serverNow;
    return timestamp ? Date.parse(timestamp) : undefined;
});
const waitingForCalendar = computed(
    () =>
        !mine.value &&
        (props.calendarRefreshing ||
            (!calendarEvents.value.length &&
                !frequency.value &&
                !kind.value &&
                !props.previousCursor &&
                !props.nextCursor)),
);
const shouldPoll = computed(
    () =>
        visibility.value === 'visible' &&
        !loading.value &&
        (waitingForCalendar.value ||
            showsWithPendingFinals.value.some(
                (event) => Date.parse(event.startsAt) <= now.value,
            )),
);
const poll = usePoll(
    30_000,
    {
        only: calendarProps,
        headers: backgroundRequestHeaders,
    },
    { mode: 'rest', autoStart: shouldPoll.value },
);
watch(shouldPoll, (active) => (active ? poll.start() : poll.stop()));

function calendarUrl(onlyMine: boolean, cursor?: string) {
    return index.url({
        query: {
            frequency: frequency.value || null,
            kind: kind.value || null,
            mine: onlyMine ? 1 : null,
            cursor: cursor ?? null,
        },
    });
}
function filter() {
    router.get(
        calendarUrl(mine.value),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                loading.value = true;
            },
            onFinish: () => {
                loading.value = false;
            },
        },
    );
}
</script>

<template>
    <div class="events-page">
        <Head :title="t('Events and shows')" />
        <div class="page-heading-with-help">
            <Heading :title="t('Events and shows')" />
            <HelpHint
                :text="
                    t(
                        'Register before the deadline and save your plan. Your dog performs at the scheduled time, even when you are offline.',
                    )
                "
            />
        </div>

        <QuestHintSlot anchors="quest-event-entry" />
        <div id="quest-event-entry" class="event-calendar-tools">
            <nav
                class="calendar-views"
                :aria-label="t('Event calendar')"
                :inert="loading"
            >
                <Link
                    v-for="onlyMine in [false, true]"
                    :key="String(onlyMine)"
                    :href="calendarUrl(onlyMine)"
                    :aria-current="mine === onlyMine ? 'page' : undefined"
                    preserve-scroll
                    @start="loading = true"
                    @finish="loading = false"
                >
                    {{ onlyMine ? t('My entries') : t('Event calendar') }}
                </Link>
            </nav>
            <form class="events-filters" @submit.prevent="filter">
                <FormField
                    id="event-kind"
                    :label="t('Event type')"
                    v-slot="{ field }"
                >
                    <select
                        v-bind="field"
                        v-model="kind"
                        class="events-select"
                        :disabled="loading"
                        @change="filter"
                    >
                        <option value="">{{ t('All events') }}</option>
                        <option value="competition">
                            {{ t('Competitions') }}
                        </option>
                        <option value="exhibition">{{ t('Dog shows') }}</option>
                    </select>
                </FormField>
                <FormField
                    id="event-frequency"
                    :label="t('Event frequency')"
                    v-slot="{ field }"
                >
                    <select
                        v-bind="field"
                        v-model="frequency"
                        class="events-select"
                        :disabled="loading"
                        @change="filter"
                    >
                        <option value="">{{ t('All frequencies') }}</option>
                        <option
                            v-for="interval in ['daily', 'weekly', 'monthly']"
                            :key="interval"
                            :value="interval"
                        >
                            {{ t(`events.frequency.${interval}`) }}
                        </option>
                    </select>
                </FormField>
            </form>
        </div>
        <section
            class="events-calendar"
            :aria-busy="loading"
            :aria-label="mine ? t('My entries') : t('Event calendar')"
        >
            <p class="catalogue-status event-note" role="status">
                <LoaderCircle
                    v-if="loading"
                    class="busy-spinner"
                    :size="16"
                    aria-hidden="true"
                />
                {{
                    loading
                        ? t('Loading…')
                        : t('Event time zone: {timezone}', { timezone })
                }}
            </p>
            <section
                v-for="group in groups"
                :key="group.discipline"
                class="calendar-discipline"
            >
                <h2>{{ t(`events.discipline.${group.discipline}`) }}</h2>
                <EventCalendarEntry :event="group.next" :now="calendarTime" />
                <details
                    v-if="group.rest.length"
                    :key="group.next.id"
                    class="calendar-other-dates"
                >
                    <summary>
                        {{
                            t('Other dates ({count})', {
                                count: number(group.rest.length),
                            })
                        }}
                        <ChevronDown :size="17" aria-hidden="true" />
                    </summary>
                    <EventCalendarEntry
                        v-for="event in group.rest"
                        :key="event.id"
                        :event="event"
                        :now="calendarTime"
                    />
                </details>
            </section>
            <SurfaceCard v-if="!calendarEvents.length" class="events-empty">
                <CalendarDays :size="36" aria-hidden="true" />
                <h2 v-if="waitingForCalendar" role="status">
                    {{ t('Updating the event calendar…') }}
                </h2>
                <h2 v-else>
                    {{
                        mine
                            ? t('No entries match these filters')
                            : t('No events match these filters')
                    }}
                </h2>
                <Link
                    v-if="mine"
                    :href="calendarUrl(false)"
                    class="text-link"
                    >{{ t('View event calendar') }}</Link
                >
                <p v-else-if="!waitingForCalendar">
                    {{ t('Try another frequency or event type.') }}
                </p>
            </SurfaceCard>
            <CursorPagination
                :previous-cursor="previousCursor ?? null"
                :next-cursor="nextCursor ?? null"
                :page-link="(cursor) => calendarUrl(mine, cursor)"
                :label="t('Event calendar')"
                :disabled="loading"
                @start="loading = true"
                @finish="loading = false"
            />
        </section>
    </div>
</template>
