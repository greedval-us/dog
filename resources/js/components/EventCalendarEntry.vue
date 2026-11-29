<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import EventCalendarFinals from '@/components/EventCalendarFinals.vue';
import EventRegulationSummary from '@/components/EventRegulationSummary.vue';
import { Button } from '@/components/ui/button';
import { useGameEventPresentation } from '@/composables/useGameEventPresentation';
import { useI18n } from '@/composables/useI18n';
import { show } from '@/routes/game-events';
import type { GameEventSummary } from '@/types/game-event';

const props = defineProps<{ event: GameEventSummary; serverNow?: string }>();
const { t, number } = useI18n();
const { date } = useGameEventPresentation();
const opensLater = computed(
    () =>
        props.event.status === 'scheduled' &&
        !!props.serverNow &&
        Date.parse(props.serverNow) < Date.parse(props.event.opensAt),
);
const action = computed(() => {
    if (props.event.status === 'completed') return t('View results');
    if (props.event.hasOwnEntry) return t('Your entry');
    return props.event.canRegister
        ? t('Prepare for this event')
        : t('View event');
});
</script>

<template>
    <article class="calendar-entry">
        <div class="calendar-entry-time">
            <time :datetime="event.startsAt">{{ date(event.startsAt) }}</time>
            <span>{{ t(`events.frequency.${event.frequency}`) }}</span>
        </div>
        <div class="calendar-entry-info">
            <EventRegulationSummary :regulation="event.regulation" compact />
            <p v-if="event.canRegister">
                {{ t('Registration closes') }}
                <time :datetime="event.closesAt">{{
                    date(event.closesAt)
                }}</time>
            </p>
            <p v-else-if="opensLater">
                {{ t('Registration opens') }}
                <time :datetime="event.opensAt">{{ date(event.opensAt) }}</time>
            </p>
            <p v-else-if="event.status !== 'scheduled'">
                {{
                    event.status === 'completed' && event.finals?.length
                        ? t('Individual judging complete')
                        : t(`events.status.${event.status}`)
                }}
            </p>
            <p
                v-else-if="
                    serverNow &&
                    Date.parse(serverNow) >= Date.parse(event.closesAt)
                "
            >
                {{ t('Registration closed') }}
            </p>
            <ul class="calendar-entry-facts">
                <li>
                    {{ t('Entry fee') }} ·
                    {{ t('{amount} coins', { amount: number(event.fee) }) }}
                </li>
                <li v-if="event.regulation?.format === 'odor_test'">
                    {{ t('Qualification') }}
                </li>
                <li v-else>
                    {{ t('First prize') }} ·
                    {{
                        t('{amount} coins', {
                            amount: number(event.prizes[0] ?? 0),
                        })
                    }}
                </li>
                <li>{{ t('Entries') }} · {{ number(event.entryCount) }}</li>
            </ul>
        </div>
        <Button
            as-child
            :variant="
                event.canRegister || event.hasOwnEntry ? 'default' : 'secondary'
            "
        >
            <Link :href="show(event.id)"
                >{{ action
                }}<span class="sr-only">
                    — {{ t(`events.discipline.${event.discipline}`) }},
                    {{ date(event.startsAt) }}</span
                ></Link
            >
        </Button>
        <EventCalendarFinals
            v-if="event.finals?.length"
            :finals="event.finals"
        />
    </article>
</template>
