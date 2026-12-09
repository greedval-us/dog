import type { ReloadOptions } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { createRenderer, ssrContextKey } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import PlayerDailyWork from './PlayerDailyWork.vue';
import type { DailyWork } from '@/types/player';

afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

it.each(['2026-09-26', '2026-09-29'])(
    'refreshes the shift once at server midnight with the device set to %s',
    async (deviceDate) => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date(deviceDate));
        const visit = {} as Parameters<
            NonNullable<ReloadOptions['onFinish']>
        >[0];
        const page = {} as Parameters<
            NonNullable<ReloadOptions['onSuccess']>
        >[0];
        const reload = vi
            .spyOn(router, 'reload')
            .mockImplementation((options) => {
                options?.onStart?.(visit);
                options?.onSuccess?.(page);
                options?.onFinish?.(visit);
            });
        const work: DailyWork = {
            completedToday: true,
            canWork: false,
            progress: 1,
            streakLength: 5,
            serverNow: '2026-09-27T23:59:00+03:00',
            resetsAt: '2026-09-28T00:00:00+03:00',
            timezone: 'Europe/Moscow',
            earnedCoins: 50,
            earnedGems: 0,
            jobs: [],
        };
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
            { ...PlayerDailyWork, render: () => null },
            { work },
        );
        app.provide(ssrContextKey, {});
        app.mount({});
        try {
            await vi.advanceTimersByTimeAsync(59_000);
            expect(reload).not.toHaveBeenCalled();
            await vi.advanceTimersByTimeAsync(1_000);
            expect(reload).toHaveBeenCalledExactlyOnceWith(
                expect.objectContaining({
                    only: ['dailyWork'],
                    headers: { 'X-DogLive-Background': '1' },
                }),
            );
            await vi.advanceTimersByTimeAsync(60_000);
            expect(reload).toHaveBeenCalledTimes(1);
        } finally {
            app.unmount();
        }
    },
);
