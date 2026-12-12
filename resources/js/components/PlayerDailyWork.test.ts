import type { ReloadOptions } from '@inertiajs/core';
import { App, router } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import {
    createRenderer,
    createSSRApp,
    defineComponent,
    h,
    ssrContextKey,
} from 'vue';
import type { DefineComponent } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import PlayerDailyWork from './PlayerDailyWork.vue';
import type { DailyWork } from '@/types/player';

afterEach(() => {
    vi.restoreAllMocks();
    vi.useRealTimers();
});

it.each([
    ['en', 'Day 3 bonus: 2 gems'],
    ['ru', 'Кристаллы за 3-й день — 2'],
])(
    'shows the actual bonus day for a shorter streak in %s',
    async (locale, bonus) => {
        const work: DailyWork = {
            completedToday: false,
            canWork: true,
            progress: 2,
            streakLength: 3,
            serverNow: '2026-09-27T12:00:00Z',
            resetsAt: '2026-09-28T00:00:00Z',
            timezone: 'UTC',
            earnedCoins: 0,
            earnedGems: 0,
            jobs: [
                { id: 9, name: 'Helper', description: '', coins: 20, gems: 2 },
            ],
        };
        const panel = defineComponent({
            setup: () => () => h(PlayerDailyWork, { work }),
        });
        const html = await renderToString(
            createSSRApp({
                render: () =>
                    h(App, {
                        initialComponent: panel as DefineComponent,
                        initialPage: {
                            component: 'PlayerProfile',
                            url: '/players/alex',
                            version: 'test',
                            rescuedProps: [],
                            flash: {},
                            rememberedState: {},
                            props: { locale, errors: {} },
                        },
                    }),
            }),
        );

        expect(html).toContain(bonus);
        expect(html.match(/class="player-work-day-icon"/g)).toHaveLength(3);
    },
);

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
