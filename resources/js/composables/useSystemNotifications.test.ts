import { createRenderer, defineComponent, nextTick, reactive } from 'vue';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useSystemNotifications } from './useSystemNotifications';
import type { SystemNotificationPage } from '@/types/notification';

const mocks = vi.hoisted(() => ({
    usePage: vi.fn(),
    useHttp: vi.fn(),
    usePoll: vi.fn(),
}));
vi.mock('@inertiajs/vue3', () => mocks);

const list = { get: vi.fn(), cancel: vi.fn(), processing: false };
const read = { patch: vi.fn(), cancel: vi.fn(), processing: false };
const count = { get: vi.fn(), cancel: vi.fn(), processing: false };
let state: ReturnType<typeof useSystemNotifications>;
let cleanup: (() => void) | undefined;
const page = reactive({
    component: 'Dashboard',
    url: '/dashboard',
    props: { systemNotificationUnreadCount: 1 },
});
const notification = {
    id: 'notification-1',
    kind: 'achievement' as const,
    title: { en: 'Achievement unlocked', ru: 'Получено достижение' },
    message: { en: 'A new award', ru: 'Новая награда' },
    createdAt: '2026-10-21T10:00:00Z',
    readAt: null,
    actionUrl: '/players/owner/achievements',
};
const response: SystemNotificationPage = {
    items: [notification],
    nextCursor: null,
    unreadCount: 1,
};

function mount() {
    const renderer = createRenderer<object, object>({
        createComment: () => ({}),
        createElement: () => ({}),
        createText: () => ({}),
        insert: () => {},
        remove: () => {},
        patchProp: () => {},
        setElementText: () => {},
        setText: () => {},
        parentNode: () => null,
        nextSibling: () => null,
    });
    const app = renderer.createApp(
        defineComponent({
            setup() {
                state = useSystemNotifications();
                return () => null;
            },
        }),
    );
    app.mount({});
    cleanup = () => app.unmount();
}

async function flush() {
    await nextTick();
    await new Promise<void>((resolve) => setTimeout(resolve, 0));
}

function startVisit(id: string, only: string[] = [], async = false) {
    const visit = {
        id,
        only,
        except: [],
        async,
        prefetch: false,
        url: new URL('https://dog.test/dashboard'),
    };
    document.dispatchEvent(
        new CustomEvent('inertia:start', { detail: { visit } }),
    );
    return visit;
}

function succeedVisit(
    visitId: string,
    url = '/dashboard',
    component = 'Dashboard',
    count = 1,
) {
    document.dispatchEvent(
        new CustomEvent('inertia:success', {
            detail: {
                visitId,
                page: {
                    url,
                    component,
                    props: { systemNotificationUnreadCount: count },
                },
            },
        }),
    );
}

beforeEach(() => {
    vi.resetAllMocks();
    vi.stubGlobal('window', {});
    vi.stubGlobal(
        'document',
        Object.assign(new EventTarget(), { hidden: false }),
    );
    page.component = 'Dashboard';
    page.url = '/dashboard';
    page.props.systemNotificationUnreadCount = 1;
    mocks.usePage.mockReturnValue(page);
    mocks.useHttp
        .mockReturnValueOnce(list)
        .mockReturnValueOnce(read)
        .mockReturnValueOnce(count);
    list.get.mockResolvedValue(response);
    read.patch.mockResolvedValue({
        readAt: '2026-10-21T10:00:00Z',
        unreadCount: 0,
    });
    count.get.mockResolvedValue({ unreadCount: 1 });
});

afterEach(() => {
    cleanup?.();
    cleanup = undefined;
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

it('refreshes the bell from a background count request without visiting the current page', async () => {
    vi.useFakeTimers();
    count.get.mockResolvedValue({ unreadCount: 4 });
    mount();
    await vi.advanceTimersByTimeAsync(60_000);
    expect(count.get).toHaveBeenCalledExactlyOnceWith(
        '/notifications/unread-count',
        {
            headers: { 'X-DogLive-Background': '1' },
        },
    );
    expect(state.unreadCount.value).toBe(4);
    expect(mocks.usePoll).not.toHaveBeenCalled();
    startVisit('fresh');
    page.props.systemNotificationUnreadCount = 6;
    await nextTick();
    succeedVisit('fresh', '/dashboard', 'Dashboard', 6);
    expect(state.unreadCount.value).toBe(6);
    expect(list.get).not.toHaveBeenCalled();
});

it('accepts a fresh poll count even when it equals the old page prop after reading', async () => {
    vi.useFakeTimers();
    mount();
    await state.markRead(notification);
    expect(state.unreadCount.value).toBe(0);

    await vi.advanceTimersByTimeAsync(60_000);
    expect(state.unreadCount.value).toBe(1);
});

it('keeps a fresh poll count when career-only navigation retains stale shared props', async () => {
    vi.useFakeTimers();
    count.get.mockResolvedValue({ unreadCount: 4 });
    mount();
    await vi.advanceTimersByTimeAsync(60_000);
    expect(state.unreadCount.value).toBe(4);

    page.url = '/dashboard?career_page=2';
    await nextTick();

    expect(state.unreadCount.value).toBe(4);
    startVisit('fresh');
    page.props.systemNotificationUnreadCount = 2;
    await nextTick();
    succeedVisit('fresh', '/dashboard', 'Dashboard', 2);
    expect(state.unreadCount.value).toBe(2);
});

it('accepts a delivered shared count equal to the old prop after ignoring a partial response', async () => {
    vi.useFakeTimers();
    count.get.mockResolvedValue({ unreadCount: 4 });
    mount();
    await vi.advanceTimersByTimeAsync(60_000);

    startVisit('career', ['career'], true);
    succeedVisit('career');
    page.url = '/dashboard?career_page=2';
    await nextTick();
    expect(state.unreadCount.value).toBe(4);

    // A full response contains a fresh count even if Vue's old prop was also 1.
    startVisit('events');
    succeedVisit('events', '/game-events', 'GameEvents');
    page.url = '/game-events';
    await nextTick();
    expect(state.unreadCount.value).toBe(1);
});

it('ignores cancelled and discarded async visits and a count predating mark-read', async () => {
    vi.useFakeTimers();
    count.get.mockResolvedValue({ unreadCount: 4 });
    mount();
    await vi.advanceTimersByTimeAsync(60_000);

    const cancelled = startVisit('cancelled');
    document.dispatchEvent(
        new CustomEvent('inertia:finish', {
            detail: { visit: { ...cancelled, cancelled: true } },
        }),
    );
    succeedVisit('cancelled');
    expect(state.unreadCount.value).toBe(4);

    startVisit('obsolete', ['systemNotificationUnreadCount'], true);
    succeedVisit('obsolete', '/game-events', 'GameEvents');
    expect(state.unreadCount.value).toBe(4);

    startVisit('reading');
    await state.markRead(notification);
    page.props.systemNotificationUnreadCount = 2;
    await nextTick();
    succeedVisit('reading', '/dashboard', 'Dashboard', 2);
    expect(state.unreadCount.value).toBe(0);
});

it('accepts a fresh count delivered with a validation error response', async () => {
    vi.useFakeTimers();
    count.get.mockResolvedValue({ unreadCount: 4 });
    mount();
    await vi.advanceTimersByTimeAsync(60_000);
    startVisit('validation');

    document.dispatchEvent(
        new CustomEvent('inertia:error', {
            detail: {
                visitId: 'validation',
                errors: { name: 'Required' },
                page: {
                    component: 'Dashboard',
                    url: '/dashboard',
                    props: { systemNotificationUnreadCount: 1 },
                },
            },
        }),
    );

    expect(state.unreadCount.value).toBe(1);
});

it('keeps the mark-read count when a previous poll returns late', async () => {
    vi.useFakeTimers();
    let finishPoll: (value: { unreadCount: number }) => void = () => {};
    count.get.mockReturnValueOnce(
        new Promise((resolve) => {
            finishPoll = resolve;
        }),
    );
    mount();
    await vi.advanceTimersByTimeAsync(60_000);
    expect(count.get).toHaveBeenCalledOnce();

    await state.markRead(notification);
    finishPoll({ unreadCount: 1 });
    await vi.advanceTimersByTimeAsync(1);
    expect(state.unreadCount.value).toBe(0);
});

it('waits for the current poll to finish and stops requests on unmount', async () => {
    vi.useFakeTimers();
    let finishPoll: (value: { unreadCount: number }) => void = () => {};
    count.get.mockReturnValueOnce(
        new Promise((resolve) => {
            finishPoll = resolve;
        }),
    );
    mount();
    await vi.advanceTimersByTimeAsync(180_000);
    expect(count.get).toHaveBeenCalledOnce();

    cleanup?.();
    cleanup = undefined;
    expect(count.cancel).toHaveBeenCalledOnce();
    finishPoll({ unreadCount: 4 });
    await vi.advanceTimersByTimeAsync(120_000);
    expect(count.get).toHaveBeenCalledOnce();
    expect(state.unreadCount.value).toBe(1);
});

it('throttles polls in hidden tabs and retries background failures silently', async () => {
    vi.useFakeTimers();
    const browserDocument = Object.assign(new EventTarget(), { hidden: true });
    vi.stubGlobal('document', browserDocument);
    count.get.mockRejectedValueOnce(new Error('offline'));
    count.get.mockResolvedValueOnce({ unreadCount: 3 });
    mount();
    await vi.advanceTimersByTimeAsync(600_000);
    expect(count.get).toHaveBeenCalledOnce();
    expect(state.unreadCount.value).toBe(1);
    expect(state.loadError.value).toBe(false);

    browserDocument.hidden = false;
    browserDocument.dispatchEvent(new Event('visibilitychange'));
    await vi.advanceTimersByTimeAsync(60_000);
    expect(count.get).toHaveBeenCalledTimes(2);
    expect(state.unreadCount.value).toBe(3);
});

it('opens gameplay notifications with their destination and removes only the read item', async () => {
    mount();
    state.open.value = true;
    await flush();
    expect(state.items.value).toEqual([notification]);
    expect(state.loaded.value).toBe(true);

    await state.markRead(notification);
    expect(read.patch).toHaveBeenCalledWith('/notifications/notification-1');
    expect(state.items.value).toEqual([]);
    expect(state.unreadCount.value).toBe(0);
});

it('does not replace the list when an obsolete request completes after closing', async () => {
    let resolve: (response: SystemNotificationPage) => void = () => {};
    list.get.mockReturnValue(
        new Promise<SystemNotificationPage>((done) => {
            resolve = done;
        }),
    );
    mount();
    state.open.value = true;
    await flush();
    state.open.value = false;
    await flush();
    resolve(response);
    await flush();
    expect(state.items.value).toEqual([]);
    expect(list.cancel).toHaveBeenCalled();
});

it('keeps notifications and offers retry if marking as read fails', async () => {
    read.patch.mockRejectedValue(new Error('offline'));
    mount();
    state.open.value = true;
    await flush();
    await state.markRead(notification);
    expect(state.actionError.value).toBe(true);
    expect(state.items.value).toEqual([notification]);
    expect(state.unreadCount.value).toBe(1);
});

it('loads the next page and marks all notifications read while retaining the count contract', async () => {
    list.get.mockResolvedValueOnce({ ...response, nextCursor: 'next-page' });
    mount();
    state.open.value = true;
    await flush();
    list.get.mockResolvedValueOnce({
        ...response,
        items: [{ ...notification, id: 'notification-2' }],
    });
    await state.load(true);
    expect(list.get).toHaveBeenLastCalledWith(
        '/notifications?cursor=next-page',
    );
    expect(state.items.value).toHaveLength(2);

    await state.markRead();
    expect(read.patch).toHaveBeenCalledWith('/notifications/read-all');
    expect(state.items.value).toEqual([]);
    expect(state.nextCursor.value).toBeNull();
});
