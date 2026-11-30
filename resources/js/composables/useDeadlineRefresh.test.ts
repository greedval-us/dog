import type { ReloadOptions } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { createRenderer, defineComponent, nextTick, ref } from 'vue';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { useDeadlineRefresh } from './useDeadlineRefresh';

let cleanup: (() => void) | undefined;
const expired = '2026-10-20T12:00:00Z';
const later = '2026-10-20T12:00:10Z';

function mountReloads(deadlines: () => string[], blocked?: () => boolean) {
    const visit = {} as Parameters<NonNullable<ReloadOptions['onFinish']>>[0];
    const page = {} as Parameters<NonNullable<ReloadOptions['onSuccess']>>[0];
    const elapsed = vi.spyOn(performance, 'now').mockReturnValue(0);
    const cancelVisit = vi.fn();
    const reload = vi.spyOn(router, 'reload').mockImplementation((options) => {
        if (!options) return;
        options.onCancelToken?.({
            cancel: () => {
                cancelVisit();
                options.onCancel?.();
                options.onFinish?.(visit);
            },
        });
        options.onStart?.(visit);
    });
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
                useDeadlineRefresh(
                    () => expired,
                    deadlines,
                    ['cooldowns', 'serverNow'],
                    blocked,
                );
                return () => null;
            },
        }),
    );
    app.mount({});
    cleanup = () => app.unmount();

    return {
        cancelVisit,
        reload,
        advance: async (milliseconds: number) => {
            elapsed.mockReturnValue(elapsed() + milliseconds);
            await vi.advanceTimersByTimeAsync(milliseconds);
        },
        finish: async (
            index: number,
            result: 'success' | 'error' | 'cancel',
        ) => {
            const options = reload.mock.calls[index]?.[0];
            if (result === 'success') {
                options?.onSuccess?.(page);
            } else if (result === 'error') {
                options?.onError?.({ action: 'Request failed' });
            } else {
                options?.onCancel?.();
            }
            options?.onFinish?.(visit);
            await nextTick();
        },
        unmount: () => {
            cleanup?.();
            cleanup = undefined;
        },
    };
}

beforeEach(() => {
    vi.useFakeTimers({
        toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'],
    });
});
afterEach(() => {
    cleanup?.();
    cleanup = undefined;
    vi.restoreAllMocks();
    vi.useRealTimers();
});

it('refreshes once at a short deadline and again for a new deadline', async () => {
    const deadlines = ref([later]);
    const { reload, advance, finish } = mountReloads(() => deadlines.value);

    await advance(9_000);
    expect(reload).not.toHaveBeenCalled();

    await advance(1_000);
    expect(reload).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({
            headers: { 'X-DogLive-Background': '1' },
            only: ['cooldowns', 'serverNow'],
        }),
    );
    await finish(0, 'success');

    await advance(5_000);
    expect(reload).toHaveBeenCalledTimes(1);

    deadlines.value = ['2026-10-20T12:00:20Z'];
    await advance(5_000);
    expect(reload).toHaveBeenCalledTimes(2);
});

it('waits for an in-progress action before refreshing expired deadlines together', async () => {
    const blocked = ref(true);
    const { reload, advance, finish } = mountReloads(
        () => ['2026-10-20T12:00:05Z', later],
        () => blocked.value,
    );

    await advance(10_000);
    expect(reload).not.toHaveBeenCalled();

    blocked.value = false;
    await nextTick();
    expect(reload).toHaveBeenCalledTimes(1);

    await finish(0, 'success');
    await advance(10_000);
    expect(reload).toHaveBeenCalledTimes(1);
});

it.each(['error', 'cancel'] as const)(
    'retries a deadline after Inertia reports %s and acknowledges it after success',
    async (result) => {
        const { reload, advance, finish } = mountReloads(() => [expired]);
        await nextTick();
        expect(reload).toHaveBeenCalledTimes(1);

        await finish(0, result);
        await advance(1_000);
        expect(reload).toHaveBeenCalledTimes(1);

        await advance(1_000);
        expect(reload).toHaveBeenCalledTimes(2);

        await finish(1, 'success');
        await advance(60_000);
        expect(reload).toHaveBeenCalledTimes(2);
    },
);

it('keeps retrying one request at a time after repeated failures', async () => {
    const { reload, advance, finish } = mountReloads(() => [expired, expired]);
    await nextTick();

    for (const [index, delay] of [
        2_000, 4_000, 8_000, 16_000, 30_000, 30_000,
    ].entries()) {
        await finish(index, 'error');
        await advance(delay - 1);
        expect(reload).toHaveBeenCalledTimes(index + 1);

        await advance(1);
        expect(reload).toHaveBeenCalledTimes(index + 2);
    }
});

it('coalesces deadlines that expire during an in-flight reload into the next reload', async () => {
    const deadlines = ref([expired]);
    const { reload, advance, finish } = mountReloads(() => deadlines.value);
    await nextTick();
    expect(reload).toHaveBeenCalledTimes(1);

    deadlines.value.push(later, '2026-10-20T12:00:05Z');
    await advance(10_000);
    expect(reload).toHaveBeenCalledTimes(1);

    await finish(0, 'success');
    expect(reload).toHaveBeenCalledTimes(2);

    await finish(1, 'success');
    await advance(10_000);
    expect(reload).toHaveBeenCalledTimes(2);
});

it('defers a scheduled retry while actions are blocked', async () => {
    const blocked = ref(false);
    const { reload, advance, finish } = mountReloads(
        () => [expired],
        () => blocked.value,
    );
    await nextTick();

    await finish(0, 'error');
    blocked.value = true;
    await advance(10_000);
    expect(reload).toHaveBeenCalledTimes(1);

    blocked.value = false;
    await nextTick();
    expect(reload).toHaveBeenCalledTimes(2);
});

it('retries a visit vetoed before Inertia starts the request', async () => {
    const { reload, advance } = mountReloads(() => [expired]);
    reload.mockImplementationOnce(() => {});
    await nextTick();
    expect(reload).toHaveBeenCalledTimes(1);

    await advance(2_000);
    expect(reload).toHaveBeenCalledTimes(2);
});

it('stops retrying when an expired deadline is no longer present', async () => {
    const deadlines = ref([expired]);
    const { reload, advance, finish } = mountReloads(() => deadlines.value);
    await nextTick();
    expect(reload).toHaveBeenCalledTimes(1);

    deadlines.value = [];
    await finish(0, 'error');
    await advance(60_000);
    expect(reload).toHaveBeenCalledTimes(1);
});

it('clears a pending retry on unmount', async () => {
    const { reload, cancelVisit, advance, finish, unmount } = mountReloads(
        () => [expired],
    );
    await nextTick();
    const activeTimers = vi.getTimerCount();

    await finish(0, 'error');
    expect(vi.getTimerCount()).toBe(activeTimers + 1);
    unmount();
    expect(cancelVisit).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(0);

    await advance(60_000);
    expect(reload).toHaveBeenCalledTimes(1);
});

it('cancels the active reload on unmount without scheduling a retry', async () => {
    const { reload, cancelVisit, advance, finish, unmount } = mountReloads(
        () => [expired],
    );
    await nextTick();

    unmount();
    expect(cancelVisit).toHaveBeenCalledTimes(1);
    expect(vi.getTimerCount()).toBe(0);

    await finish(0, 'error');
    expect(vi.getTimerCount()).toBe(0);
    await advance(60_000);
    expect(reload).toHaveBeenCalledTimes(1);
});

it('does not dispatch a queued deadline reload when its owner unmounts in the same tick', async () => {
    const blocked = ref(true);
    const { reload, unmount } = mountReloads(
        () => [expired],
        () => blocked.value,
    );
    await nextTick();

    blocked.value = false;
    queueMicrotask(unmount);
    await nextTick();
    await nextTick();

    expect(reload).not.toHaveBeenCalled();
    expect(vi.getTimerCount()).toBe(0);
});
