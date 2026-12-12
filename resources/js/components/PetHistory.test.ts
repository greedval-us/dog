import { renderToString } from '@vue/server-renderer';
import {
    createRenderer,
    defineComponent,
    h,
    nextTick,
    ref,
    ssrContextKey,
} from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import PetHistory from './PetHistory.vue';
import PetHistoryEntry from './PetHistoryEntry.vue';
import type { PlayerPet } from '@/types/pet';
import type { PetHistoryPage } from '@/types/pet-history';

const request = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
    cancel: vi.fn(),
    processing: false,
}));
const reload = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/vue3', async () => {
    const actual =
        await vi.importActual<typeof import('@inertiajs/vue3')>(
            '@inertiajs/vue3',
        );
    return {
        ...actual,
        router: { reload },
        useHttp: () => request,
        usePage: () => ({ props: { locale: 'en' } }),
    };
});
let cleanup: (() => void) | undefined;
afterEach(() => {
    cleanup?.();
    cleanup = undefined;
    vi.resetAllMocks();
});

it('shows the action duration, costs and measured changes in a history entry', async () => {
    const html = await renderToString(
        h(PetHistoryEntry, {
            entry: {
                id: 1,
                kind: 'action',
                eventCode: 'care',
                title: 'Walk',
                message: null,
                occurredAt: '2026-10-16T03:00:00Z',
                details: {
                    durationSeconds: 65,
                    coins: -4,
                    changes: [
                        {
                            metric: 'mood',
                            before: 20,
                            after: 21.25,
                            delta: 1.25,
                            unit: 'percent',
                        },
                    ],
                },
            },
        }),
    );

    expect(html).toContain('Walk');
    expect(html).toContain('1 min 5 sec');
    expect(html).toContain('-4');
    expect(html).toContain('+1.25%');
    expect(html).toContain('20% → 21.25%');
});

it('shows a sale price without attributing a gain to the new owner', async () => {
    const html = await renderToString(
        h(PetHistoryEntry, {
            entry: {
                id: 2,
                kind: 'action',
                eventCode: 'ownership_changed',
                title: 'New owner',
                message: null,
                occurredAt: '2026-10-16T03:00:00Z',
                details: { salePrice: 137 },
            },
        }),
    );

    expect(html).toContain('Sale price in coins');
    expect(html).toContain('137');
    expect(html).not.toContain('+137');
    expect(html).not.toContain('-137');
});

function petFixture(): PlayerPet {
    return {
        id: 7,
        name: 'Rey',
        breed: 'Shepherd',
        sex: 'male',
        coatColor: 'black',
        size: 'large',
        generation: 1,
        description: null,
        bornAt: '2026-08-01',
        age: { months: 18, years: 1, remainingMonths: 6, stage: 'adult' },
        isPurebred: true,
        isFavorite: true,
        hasPedigree: false,
        lifecycle: {
            status: 'active',
            archivedAt: null,
            canRetire: false,
            retirementEligibleAt: '2026-11-01T00:00:00Z',
            automaticRetirementAt: '2027-02-01T00:00:00Z',
        },
        traits: [],
        states: {
            health: 100,
            energy: 100,
            satiety: 100,
            hydration: 100,
            mood: 100,
            cleanliness: 100,
            bond: 100,
        },
        energy: { value: 100, maximum: 100 },
        stats: {
            endurance: { value: 20, potential: 100 },
            speed: { value: 20, potential: 100 },
            strength: { value: 20, potential: 100 },
            agility: { value: 20, potential: 100 },
            obedience: { value: 20, potential: 100 },
            intelligence: { value: 20, potential: 100 },
        },
    };
}

it('loads history passively after pet updates and generates thoughts on mount and manual refresh', async () => {
    const response: PetHistoryPage = {
        data: [],
        events: [],
        nextCursor: null,
        previousCursor: null,
        kind: 'action',
        period: 7,
        periods: [7, 30],
        retentionDays: 30,
    };
    request.get.mockResolvedValue(response);
    request.post.mockImplementation((_url, options) => {
        options.onSuccess(undefined, { headers: {} });
        return Promise.resolve();
    });
    const pet = ref(petFixture());
    const history = ref<{ refresh: () => Promise<void> }>();
    const HistoryLifecycle = Object.assign({}, PetHistory, {
        render: () => null,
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
            setup: () => () =>
                h(HistoryLifecycle, { pet: pet.value, ref: history }),
        }),
    );
    app.provide(ssrContextKey, {});
    app.mount({});
    cleanup = () => app.unmount();
    await nextTick();
    await new Promise<void>((resolve) => setTimeout(resolve, 0));
    expect(request.post).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/thoughts',
        expect.any(Object),
    );
    expect(reload).not.toHaveBeenCalled();
    expect(request.get).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/history?kind=action',
        undefined,
    );
    request.get.mockClear();
    request.post.mockClear();

    pet.value = { ...pet.value, name: 'Rey after polling' };
    await nextTick();
    await new Promise<void>((resolve) => setTimeout(resolve, 0));

    expect(request.post).not.toHaveBeenCalled();
    expect(reload).not.toHaveBeenCalled();
    expect(request.get).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/history?kind=action&period=7',
        {
            headers: { 'X-DogLive-Background': '1' },
        },
    );

    request.get.mockClear();
    request.post.mockClear();
    request.post.mockImplementationOnce((_url, options) => {
        options.onSuccess(undefined, {
            headers: { 'x-doglive-thought-recorded': '1' },
        });
        return Promise.resolve();
    });
    await history.value?.refresh();

    expect(request.post).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/thoughts',
        expect.any(Object),
    );
    expect(reload).toHaveBeenCalledExactlyOnceWith({
        only: ['onboarding', 'auth', 'systemNotificationUnreadCount'],
        headers: { 'X-DogLive-Background': '1' },
    });
    expect(request.get).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/history?kind=action&period=7',
        undefined,
    );
});
