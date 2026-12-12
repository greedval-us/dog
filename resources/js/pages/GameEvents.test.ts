import { App, router } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h, nextTick, ssrContextKey } from 'vue';
import { createTestRenderer } from '@/lib/testRenderer';
import type { DefineComponent } from 'vue';
import { expect, it, vi } from 'vite-plus/test';
import GameEvents from './GameEvents.vue';
import type {
    GameEventFilters,
    GameEventFinal,
    GameEventSummary,
} from '@/types/game-event';

const pollConfig = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async () => {
    const inertia =
        await vi.importActual<typeof import('@inertiajs/vue3')>(
            '@inertiajs/vue3',
        );
    return {
        ...inertia,
        usePoll: (...args: Parameters<typeof inertia.usePoll>) => {
            pollConfig(...args);
            return inertia.usePoll(...args);
        },
    };
});

function eventFixture(
    overrides: Partial<GameEventSummary> = {},
): GameEventSummary {
    return {
        id: 7,
        discipline: 'nosework',
        frequency: 'daily',
        status: 'scheduled',
        opensAt: '2026-10-03T00:00:00Z',
        closesAt: '2026-10-04T18:00:00Z',
        startsAt: '2026-10-04T18:15:00Z',
        fee: 25,
        prizes: [100, 60, 40],
        entryCount: 0,
        calculationVersion: 3,
        offspringLimits: { min: 3, max: 5 },
        fieldSize: 8,
        participationRules: {
            playerDailyLimit: 3,
            petDailyLimit: 2,
            petRestHours: 2,
        },
        canRegister: true,
        stages: [],
        regulation: {
            version: 2,
            system: 'rkf',
            rank: 'qualifying',
            rankLabel: 'Qualification trial',
            country: 'RU',
            region: 'moscow',
            judgeId: 'judge-1',
            judgeName: 'Judge One',
            format: 'odor_test',
        },
        hasOwnEntry: false,
        ...overrides,
    };
}

async function renderCalendar(
    events: GameEventSummary[],
    locale = 'en',
    filters?: GameEventFilters,
    nextCursor?: string,
    openEventPreviews: GameEventSummary[] = [],
    serverNow?: string,
    calendarRefreshing = false,
    eventTimezone = 'Europe/Moscow',
) {
    const panel = defineComponent({
        setup: () => () =>
            h(GameEvents, {
                events,
                filters,
                nextCursor,
                openEventPreviews,
                serverNow,
                calendarRefreshing,
            }),
    });

    return renderToString(
        createSSRApp({
            render: () =>
                h(App, {
                    initialComponent: panel as DefineComponent,
                    initialPage: {
                        component: 'GameEvents',
                        url: '/game-events',
                        version: 'test',
                        rescuedProps: [],
                        flash: {},
                        rememberedState: {},
                        props: { locale, eventTimezone, errors: {} },
                    },
                }),
        }),
    );
}

it.each(['en', 'ru'])(
    'offers a qualification instead of advertising a podium payout for odor tests in %s',
    async (locale) => {
        const html = await renderCalendar([eventFixture()], locale);
        expect(html).toContain(
            locale === 'ru' ? 'Квалификация' : 'Qualification',
        );
        expect(html).not.toContain(
            locale === 'ru' ? 'Главный приз' : 'First prize',
        );
        expect(html).not.toContain(locale === 'ru' ? '100 монет' : '100 coins');
    },
);

it('shows the next open start for each discipline before the additional dates', async () => {
    const html = await renderCalendar([
        eventFixture({
            id: 1,
            discipline: 'agility',
            status: 'completed',
            canRegister: false,
        }),
        eventFixture({ id: 2, discipline: 'nosework' }),
        eventFixture({ id: 3, discipline: 'agility' }),
        eventFixture({ id: 4, discipline: 'agility' }),
    ]);
    const links = [...html.matchAll(/<a[^>]+href="([^"]+)"[^>]*>/g)].map(
        (match) => match[1],
    );
    const eventLinks = links.filter((link) => /\/game-events\/\d+$/.test(link));
    expect(eventLinks).toEqual([
        '/game-events/2',
        '/game-events/3',
        '/game-events/4',
        '/game-events/1',
    ]);
    const otherDates = html.match(/<details[^>]*>[\s\S]*?<\/details>/)?.[0];
    expect(otherDates).toContain('Other starts (2)');
    expect(otherDates).toContain('/game-events/1');
    expect(otherDates).toContain('/game-events/4');
    expect(otherDates).not.toContain('/game-events/3');
});

it('keeps personal entries, event type and frequency when moving to the next page', async () => {
    const html = await renderCalendar(
        [eventFixture({ hasOwnEntry: true })],
        'ru',
        { mine: true, frequency: 'monthly', kind: 'exhibition' },
        'next-event-page',
    );
    expect(html).toContain('Твоя заявка');
    const href = html.match(/href="([^"]*cursor=next-event-page[^"]*)"/)?.[1];
    const params = new URL(
        href!.replaceAll('&amp;', '&'),
        'https://example.test',
    ).searchParams;
    expect(Object.fromEntries(params)).toEqual({
        mine: '1',
        frequency: 'monthly',
        kind: 'exhibition',
        cursor: 'next-event-page',
    });
});

it('adds open starts from beyond the current page without repeating an event', async () => {
    const current = eventFixture({ id: 1, discipline: 'agility' });
    const preview = eventFixture({ id: 31, discipline: 'canicross' });
    const html = await renderCalendar([current], 'en', undefined, 'next', [
        current,
        preview,
    ]);

    expect(html.match(/href="\/game-events\/1"/g)).toHaveLength(1);
    expect(html.match(/href="\/game-events\/31"/g)).toHaveLength(1);
    expect(html).not.toContain('class="calendar-other-dates"');
});

it.each([
    ['2026-10-02T23:59:59Z', 'Registration opens'],
    ['2026-10-04T18:00:00Z', 'Registration closed'],
])(
    'ignores stale registration permissions outside the window at %s',
    async (serverNow, message) => {
        const html = await renderCalendar(
            [eventFixture()],
            'en',
            undefined,
            undefined,
            [],
            serverNow,
            true,
        );
        expect(html).toContain(message);
        expect(html).not.toContain('Prepare for this event');
    },
);

it('refreshes the calendar once as registration opens and again when it closes', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    const elapsed = vi.spyOn(performance, 'now').mockReturnValue(0);
    const reload = vi.spyOn(router, 'reload').mockImplementation((options) => {
        options?.onStart?.({} as never);
        options?.onSuccess?.({} as never);
        options?.onFinish?.({} as never);
    });
    const renderer = createTestRenderer();
    const panel = Object.assign({}, GameEvents, { render: () => null });
    const event = eventFixture({
        opensAt: '2026-10-04T17:59:55Z',
        canRegister: false,
    });
    const app = renderer.createApp({
        setup: () => () =>
            h(panel, {
                events: [eventFixture({ id: 1 })],
                openEventPreviews: [event],
                serverNow: '2026-10-04T17:59:50Z',
            }),
    });
    app.provide(ssrContextKey, {});
    try {
        app.mount({});
        await nextTick();
        expect(reload).not.toHaveBeenCalled();
        elapsed.mockReturnValue(5_000);
        await vi.advanceTimersByTimeAsync(5_000);
        expect(reload).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({
                only: expect.arrayContaining([
                    'events',
                    'openEventPreviews',
                    'serverNow',
                ]),
                headers: { 'X-DogLive-Background': '1' },
            }),
        );
        elapsed.mockReturnValue(10_000);
        await vi.advanceTimersByTimeAsync(5_000);
        expect(reload).toHaveBeenCalledTimes(2);
    } finally {
        app.unmount();
        vi.restoreAllMocks();
        vi.useRealTimers();
    }
});

it.each([
    { empty: true, refreshing: false, active: true },
    { empty: false, refreshing: true, active: true },
    { empty: false, refreshing: false, active: false },
])(
    'polls an empty or recovering public calendar ($empty, $refreshing)',
    async ({ empty, refreshing, active }) => {
        pollConfig.mockClear();
        const html = await renderCalendar(
            empty ? [] : [eventFixture()],
            'ru',
            undefined,
            undefined,
            [],
            undefined,
            refreshing,
        );
        expect(pollConfig).toHaveBeenCalledWith(
            30_000,
            expect.objectContaining({
                only: expect.arrayContaining(['calendarRefreshing', 'events']),
            }),
            { mode: 'rest', autoStart: active },
        );
        if (empty) expect(html).toContain('Обновляем календарь соревнований');
    },
);

it.each([true, false])(
    'does not poll a regular empty filtered list (mine: %s)',
    async (mine) => {
        pollConfig.mockClear();
        await renderCalendar([], 'en', {
            mine,
            frequency: 'weekly',
            kind: null,
        });
        expect(pollConfig).toHaveBeenCalledWith(30_000, expect.anything(), {
            mode: 'rest',
            autoStart: false,
        });
    },
);

it('links an empty personal calendar back to events with the same filters', async () => {
    const html = await renderCalendar([], 'en', {
        mine: true,
        frequency: 'weekly',
        kind: null,
    });
    expect(html).toContain('No entries match these filters');
    expect(html).toMatch(
        /<a[^>]+href="\/game-events\?frequency=weekly"[^>]*>View event calendar<\/a>/,
    );
});

function finalFixture(overrides: Partial<GameEventFinal> = {}): GameEventFinal {
    return {
        id: 502,
        discipline: 'couple',
        startsAt: '2026-10-04T19:10:00Z',
        status: 'scheduled',
        hasOwnEntry: false,
        teams: [],
        ...overrides,
    };
}

it.each(['ru', 'en'])(
    'shows the time, dogs and applicant for each qualified team in %s',
    async (locale) => {
        const final = finalFixture({
            status: 'locked',
            hasOwnEntry: true,
            teams: [
                { id: 1, ownerName: 'Iris', members: ['Astra', 'Atlas'] },
                { id: 2, ownerName: null, members: ['Pico', 'Milo'] },
            ],
        });
        const html = await renderCalendar(
            [eventFixture({ discipline: 'conformation', finals: [final] })],
            locale,
        );
        expect(html).toContain('href="/game-events/502"');
        expect(html).toContain('datetime="2026-10-04T19:10:00Z"');
        expect(html).toMatch(
            locale === 'ru' ? /22:10 МСК/ : /10:10 PM MSK|22:10 MSK/i,
        );
        expect(html).toContain(
            locale === 'ru' ? 'Допущенные команды (2)' : 'Qualified teams (2)',
        );
        expect(html).toContain(
            locale === 'ru' ? 'Заявитель — Iris' : 'Entered by Iris',
        );
        expect(html).toContain(locale === 'ru' ? 'Твоя заявка' : 'Your entry');
        expect(html).toContain('Astra, Atlas');
        expect(html).toContain('Pico, Milo');
    },
);

it('uses the configured time zone for finals and time labels', async () => {
    const html = await renderCalendar(
        [
            eventFixture({
                discipline: 'conformation',
                finals: [finalFixture()],
            }),
        ],
        'ru',
        undefined,
        undefined,
        [],
        undefined,
        false,
        'Asia/Tokyo',
    );

    expect(html).toContain('Часовой пояс событий — Asia/Tokyo');
    expect(html).toContain('04:10 Asia/Tokyo');
});

it('distinguishes pending selection, an empty qualified field and cancellation', async () => {
    const pending = finalFixture({
        hasOwnEntry: true,
        teams: [
            { id: 3, ownerName: 'Applicant', members: ['Not yet admitted'] },
        ],
    });
    const empty = finalFixture({
        id: 503,
        discipline: 'progeny',
        status: 'completed',
    });
    const cancelled = finalFixture({
        id: 504,
        discipline: 'breeders',
        status: 'cancelled',
        teams: pending.teams,
    });
    const html = await renderCalendar([
        eventFixture({
            discipline: 'conformation',
            finals: [pending, empty, cancelled],
        }),
    ]);
    expect(html).toContain('Teams will be listed after selection.');
    expect(html).toContain('No teams qualified for this final.');
    expect(html).toContain('Final cancelled');
    expect(html).toContain('Your entry');
    expect(html).not.toContain('Qualified teams (');
    expect(html).not.toContain('Not yet admitted');
});

it('keeps a finished individual show with a pending final ahead of archived shows', async () => {
    const archive = eventFixture({
        id: 30,
        discipline: 'conformation',
        status: 'completed',
        canRegister: false,
    });
    const active = {
        ...archive,
        id: 31,
        finals: [finalFixture({ status: 'locked', hasOwnEntry: true })],
    };
    const nextShow = eventFixture({
        id: 32,
        discipline: 'conformation',
        hasOwnEntry: true,
    });
    const html = await renderCalendar([archive, active, nextShow], 'en', {
        mine: true,
        frequency: null,
        kind: 'exhibition',
    });
    expect(html.indexOf('href="/game-events/31"')).toBeLessThan(
        html.indexOf('class="calendar-other-dates"'),
    );
    expect(html.indexOf('href="/game-events/30"')).toBeGreaterThan(
        html.indexOf('class="calendar-other-dates"'),
    );
    expect(html).toContain('Individual judging complete');
});

it('keeps a show whose finals are underway visible ahead of a future open show for spectators', async () => {
    const live = eventFixture({
        id: 71,
        discipline: 'conformation',
        status: 'locked',
        canRegister: false,
        finals: [finalFixture({ status: 'locked' })],
    });
    const upcoming = eventFixture({
        id: 72,
        discipline: 'conformation',
        startsAt: '2026-10-06T18:00:00Z',
    });
    const html = await renderCalendar(
        [live, upcoming],
        'en',
        undefined,
        undefined,
        [],
        '2026-10-04T19:00:00Z',
    );
    const additional = html.indexOf('class="calendar-other-dates"');
    expect(html.indexOf('href="/game-events/502"')).toBeGreaterThan(-1);
    expect(html.indexOf('href="/game-events/502"')).toBeLessThan(additional);
    expect(html.indexOf('href="/game-events/72"')).toBeGreaterThan(additional);
});

it.each([
    { now: '2026-10-04T18:00:00Z', status: 'scheduled', active: false },
    { now: '2026-10-04T18:40:00Z', status: 'scheduled', active: true },
    { now: '2026-10-04T19:00:00Z', status: 'locked', active: true },
    { now: '2026-10-04T19:40:00Z', status: 'completed', active: false },
    { now: '2026-10-04T18:40:00Z', status: 'cancelled', active: false },
] as const)(
    'refreshes the calendar in the background only during the show and pending finals ($now, $status)',
    async ({ now, status, active }) => {
        pollConfig.mockClear();
        await renderCalendar(
            [
                eventFixture({
                    discipline: 'conformation',
                    finals: [finalFixture({ status })],
                }),
            ],
            'en',
            undefined,
            undefined,
            [],
            now,
        );
        expect(pollConfig).toHaveBeenCalledWith(
            30_000,
            {
                only: [
                    'events',
                    'openEventPreviews',
                    'nextCursor',
                    'previousCursor',
                    'serverNow',
                    'calendarRefreshing',
                ],
                headers: { 'X-DogLive-Background': '1' },
            },
            { mode: 'rest', autoStart: active },
        );
    },
);
