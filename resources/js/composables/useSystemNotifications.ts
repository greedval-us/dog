import { useHttp, usePage } from '@inertiajs/vue3';
import {
    partialReloadRequestsProp,
    router,
    type Page,
    type SharedPageProps,
} from '@inertiajs/core';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import {
    index,
    readAll,
    unreadCount as unreadCountRoute,
    update,
} from '@/routes/notifications';
import type {
    SystemNotification,
    SystemNotificationPage,
} from '@/types/notification';

export function useSystemNotifications() {
    const page = usePage();
    const open = ref(false);
    const items = ref<SystemNotification[]>([]);
    const nextCursor = ref<string | null>(null);
    const unreadCount = ref(page.props.systemNotificationUnreadCount);
    const loadError = ref(false);
    const actionError = ref(false);
    const loaded = ref(false);
    const listRequest = useHttp<Record<string, never>, SystemNotificationPage>(
        {},
    );
    const readRequest = useHttp<
        Record<string, never>,
        { readAt: string; unreadCount: number }
    >({});
    const countRequest = useHttp<
        Record<string, never>,
        { unreadCount: number }
    >({});
    const busy = computed(
        () => listRequest.processing || readRequest.processing,
    );
    const loading = computed(() => listRequest.processing);
    let generation = 0;
    let countRevision = 0;
    let active = true;
    let pollTimer: ReturnType<typeof setTimeout> | undefined;
    let hiddenTicks = 0;
    const countVisits = new Map<
        string,
        {
            revision: number;
            component: string;
            pathname: string;
            async: boolean;
        }
    >();
    const removeVisitListeners = [
        router.on('start', ({ detail: { visit } }) => {
            if (
                !visit.prefetch &&
                ((!visit.only.length && !visit.except.length) ||
                    partialReloadRequestsProp(
                        visit,
                        'systemNotificationUnreadCount',
                    ))
            ) {
                countVisits.set(visit.id, {
                    revision: countRevision,
                    component: page.component,
                    pathname: visit.url.pathname,
                    async: visit.async,
                });
            }
        }),
        router.on('success', ({ detail: { page: response, visitId } }) => {
            acceptVisitCount(visitId, response);
        }),
        router.on('error', ({ detail: { page: response, visitId } }) => {
            if (response) acceptVisitCount(visitId, response);
        }),
        router.on('finish', ({ detail: { visit } }) => {
            countVisits.delete(visit.id);
        }),
    ];

    function acceptVisitCount(
        visitId: string | undefined,
        response: Page<SharedPageProps>,
    ) {
        const visit = visitId ? countVisits.get(visitId) : undefined;
        if (!active || !visit || visit.revision !== countRevision) return;
        // Inertia can emit success with the current page after discarding an
        // obsolete async response. Do not treat that as a fresh count.
        if (
            visit.async &&
            (response.component !== visit.component ||
                new URL(response.url, 'http://localhost').pathname !==
                    visit.pathname)
        )
            return;
        setUnreadCount(response.props.systemNotificationUnreadCount);
    }

    function setUnreadCount(count: number) {
        countRevision++;
        unreadCount.value = count;
    }

    function resetHiddenTicks() {
        hiddenTicks = 0;
    }

    function schedulePoll() {
        pollTimer = setTimeout(() => void pollUnreadCount(), 60_000);
    }

    async function pollUnreadCount() {
        try {
            if (globalThis.document?.hidden && hiddenTicks++ % 10 !== 0) return;
            if (readRequest.processing) return;
            const revision = countRevision;
            const response = await countRequest.get(unreadCountRoute.url(), {
                headers: backgroundRequestHeaders,
            });
            if (active && revision === countRevision)
                setUnreadCount(response.unreadCount);
        } catch {
            // Keep the last known count and retry on the next scheduled tick.
        } finally {
            if (active) schedulePoll();
        }
    }

    onMounted(() => {
        globalThis.document?.addEventListener(
            'visibilitychange',
            resetHiddenTicks,
        );
        schedulePoll();
    });
    watch(
        () => page.url,
        () => {
            open.value = false;
        },
    );
    watch(open, (value) => {
        if (value) {
            void load();
        } else {
            generation++;
            listRequest.cancel();
        }
    });
    onUnmounted(() => {
        active = false;
        for (const remove of removeVisitListeners) remove();
        countVisits.clear();
        generation++;
        clearTimeout(pollTimer);
        globalThis.document?.removeEventListener(
            'visibilitychange',
            resetHiddenTicks,
        );
        countRequest.cancel();
        listRequest.cancel();
        readRequest.cancel();
    });

    async function load(older = false) {
        if (busy.value || (older && !nextCursor.value)) return;
        const currentGeneration = ++generation;
        loadError.value = false;
        actionError.value = false;
        if (!older) loaded.value = false;
        try {
            const response = await listRequest.get(
                index.url({
                    query: older ? { cursor: nextCursor.value } : {},
                }),
            );
            if (!active || currentGeneration !== generation) return;
            items.value = older
                ? [...items.value, ...response.items]
                : response.items;
            nextCursor.value = response.nextCursor;
            setUnreadCount(response.unreadCount);
            loaded.value = true;
        } catch {
            if (active && currentGeneration === generation)
                loadError.value = true;
        }
    }

    async function markRead(notification?: SystemNotification) {
        if (busy.value) return;
        countRevision++;
        actionError.value = false;
        try {
            const response = await readRequest.patch(
                notification ? update.url(notification.id) : readAll.url(),
            );
            if (!active) return;
            items.value = notification
                ? items.value.filter((item) => item.id !== notification.id)
                : [];
            if (!notification) nextCursor.value = null;
            setUnreadCount(response.unreadCount);
        } catch {
            if (active) actionError.value = true;
        }
    }

    return {
        open,
        items,
        nextCursor,
        unreadCount,
        loadError,
        actionError,
        loaded,
        busy,
        loading,
        load,
        markRead,
    };
}
