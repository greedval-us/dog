import { useServerClock } from '@/composables/useServerClock';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, shallowRef, watch } from 'vue';

const initialRetryDelay = 2_000;
const maxRetryDelay = 30_000;

export function useDeadlineRefresh(
    serverNow: () => string,
    deadlines: () => string[],
    only: string[],
    blocked: () => boolean = () => false,
) {
    const clock = useServerClock(serverNow);
    const state = shallowRef<'inactive' | 'ready' | 'waiting'>('inactive');
    const acknowledged = new Set<string>();
    let retryTimer: ReturnType<typeof setTimeout> | undefined;
    let retryDelay = initialRetryDelay;
    let cancelVisit: VoidFunction | undefined;

    onMounted(() => {
        state.value = 'ready';
    });
    onBeforeUnmount(() => {
        state.value = 'inactive';
        clearTimeout(retryTimer);
        cancelVisit?.();
        cancelVisit = undefined;
    });

    watch(
        () =>
            [
                state.value,
                clock.now.value,
                [...deadlines()],
                blocked(),
            ] as const,
        async ([status, now, dates, isBlocked]) => {
            if (status !== 'ready' || !now || isBlocked) return;
            const expired = dates.filter(
                (date) => !acknowledged.has(date) && Date.parse(date) <= now,
            );
            if (!expired.length) {
                retryDelay = initialRetryDelay;
                return;
            }

            state.value = 'waiting';
            // Allow teardown in the current render cycle to cancel queued work.
            await Promise.resolve();
            if (state.value !== 'waiting') return;
            if (blocked()) {
                state.value = 'ready';
                return;
            }
            let started = false;
            let succeeded = false;

            function finish(): void {
                cancelVisit = undefined;
                if (state.value === 'inactive') return;

                if (succeeded) {
                    for (const date of expired) acknowledged.add(date);
                    retryDelay = initialRetryDelay;
                    state.value = 'ready';
                    return;
                }

                retryTimer = setTimeout(() => {
                    retryTimer = undefined;
                    state.value = 'ready';
                }, retryDelay);
                retryDelay = Math.min(retryDelay * 2, maxRetryDelay);
            }

            router.reload({
                only,
                headers: backgroundRequestHeaders,
                onCancelToken: ({ cancel }) => {
                    cancelVisit = cancel;
                },
                onStart: () => {
                    started = true;
                },
                onSuccess: () => {
                    succeeded = true;
                },
                onHttpException: () => false,
                onNetworkError: () => false,
                onFinish: finish,
            });
            // A visit vetoed by inertia:before never starts or calls onFinish.
            if (!started) finish();
        },
    );
    return clock;
}
