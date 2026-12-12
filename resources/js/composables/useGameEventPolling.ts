import { router, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import type { GameEventEntry, GameEventSummary } from '@/types/game-event';

export function useGameEventPolling(
    status: () => GameEventSummary['status'],
    pending: () => boolean,
    entries: () => Pick<GameEventEntry, 'id' | 'status'>[],
): void {
    const active = computed(
        () => status() === 'scheduled' || status() === 'locked',
    );
    const poll = usePoll(
        30_000,
        {
            only: ['event', 'entry', 'ownEntries', 'serverNow'],
            headers: backgroundRequestHeaders,
        },
        { mode: 'rest', autoStart: active.value && !pending() },
    );
    watch([active, pending], ([isActive, isPending]) => {
        if (isActive && !isPending) poll.start();
        else poll.stop();
    });
    const entryStatuses = computed(
        () => new Map(entries().map(({ id, status }) => [id, status])),
    );
    watch(entryStatuses, (current, previous) => {
        for (const [id, status] of current) {
            const prior = previous.get(id);
            if (
                (prior === 'registered' || prior === 'frozen') &&
                (status === 'completed' || status === 'withdrawn')
            ) {
                router.reload({
                    only: ['auth'],
                    headers: backgroundRequestHeaders,
                });
                break;
            }
        }
    });
}
