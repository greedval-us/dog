import { createRenderer, defineComponent } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { useCareItems } from './useCareItems';
import type { CareItem, CareItemSelection, CareOption } from '@/types/pet-care';

function option(attributes: Partial<CareOption> = {}): CareOption {
    return {
        id: 'meal',
        group: 'feed',
        label: 'Meal',
        duration: 60,
        cooldown: 60,
        energy: 0,
        baseEnergy: 0,
        grantedEffects: [],
        statusRecovery: {},
        optional: [],
        requirements: ['food'],
        uses: { food: 3 },
        effects: {},
        reason: null,
        reasonCode: null,
        gainsByQuality: {},
        ...attributes,
    };
}
function item(attributes: Partial<CareItem> = {}): CareItem {
    return {
        id: 1,
        category: 'food',
        name: 'Food',
        imageUrl: null,
        quality: 5,
        bonuses: {},
        grantedEffects: [],
        risks: [],
        bonus: {},
        remainingUses: 10,
        ...attributes,
    };
}
function page(items: CareItem[], nextCursor: string | null = null): Response {
    return Response.json({ items, nextCursor });
}

function pendingResponse() {
    let resolve!: (value: Response) => void;
    let reject!: (error: Error) => void;
    const promise = new Promise<Response>((settle, fail) => {
        resolve = settle;
        reject = fail;
    });
    return { promise, resolve, reject };
}
function mountLoader(
    selected: () => CareOption | undefined,
    selection: CareItemSelection,
) {
    let loader!: ReturnType<typeof useCareItems>;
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
                loader = useCareItems(selected, () => selection);
                return () => null;
            },
        }),
    );
    app.mount({});
    return { loader, unmount: () => app.unmount() };
}

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('care supply loading', () => {
    it('ignores a late response after choosing another variant', async () => {
        const formerRequired = pendingResponse();
        const formerOptional = pendingResponse();
        const toy = item({ id: 2, category: 'toys' });
        const request = vi
            .spyOn(globalThis, 'fetch')
            .mockReturnValueOnce(formerRequired.promise)
            .mockReturnValueOnce(formerOptional.promise)
            .mockResolvedValueOnce(page([toy]));
        let selected = option({ optional: ['toys'] });
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(() => selected, selection);

        const firstLoad = loader.load();
        await Promise.resolve();
        selected = option({
            id: 'toy',
            group: 'play',
            requirements: ['toys'],
            uses: { toys: 1 },
        });
        await loader.load();
        formerRequired.resolve(page([item()], 'stale-cursor'));
        formerOptional.reject(new Error('Late error'));
        await firstLoad;

        expect(loader.items.value).toEqual([toy]);
        expect(loader.cursors.value).toEqual({ toys: null });
        expect(selection).toEqual({ toys: 2 });
        expect(loader.states.value).toEqual({});
        expect(
            request.mock.calls.map(([, config]) => config?.signal?.aborted),
        ).toEqual([true, true, false]);
        unmount();
    });

    it('cancels pending loading on unmount without accepting its later result', async () => {
        const pending = pendingResponse();
        const request = vi
            .spyOn(globalThis, 'fetch')
            .mockReturnValueOnce(pending.promise);
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(() => option(), selection);

        const loading = loader.load();
        await Promise.resolve();
        unmount();
        pending.resolve(page([item()]));
        await loading;

        expect(request.mock.calls[0][1]?.signal?.aborted).toBe(true);
        expect(loader.items.value).toEqual([]);
        expect(selection).toEqual({});
    });

    it('stops the inventory request when unmounted in the same tick', async () => {
        const send = vi.fn();
        const body = '{"items":[],"nextCursor":null}';
        vi.stubGlobal('document', { cookie: '' });
        vi.stubGlobal(
            'XMLHttpRequest',
            class {
                status = 200;
                responseText = body;
                onload?: () => void;
                open() {}
                setRequestHeader() {}
                getAllResponseHeaders() {
                    return '';
                }
                send() {
                    send();
                    this.onload?.();
                }
            },
        );
        const fetchRequest = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValue(page([]));
        const { loader, unmount } = mountLoader(() => option(), {});

        const loading = loader.load();
        unmount();
        await loading;

        expect(send).not.toHaveBeenCalled();
        expect(fetchRequest).not.toHaveBeenCalled();
        expect(loader.states.value).toEqual({});
    });

    it('retries failed supplies and selects a required item once the response succeeds', async () => {
        vi.spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(Response.json({}, { status: 503 }))
            .mockResolvedValueOnce(page([item()]));
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(() => option(), selection);

        await loader.load();
        expect(selection).toEqual({});
        await loader.load('food');

        expect(selection).toEqual({ food: 1 });
        unmount();
    });

    it('uses category cursors and required uses while omitting duplicate inventory items', async () => {
        const request = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(page([item()], 'food-next'))
            .mockResolvedValueOnce(
                page([item(), item({ id: 2 }), item({ id: 2 })]),
            );
        const { loader, unmount } = mountLoader(() => option(), {});

        await loader.load();
        await loader.load('food');

        expect(request).toHaveBeenLastCalledWith(
            '/care-items?category=food&uses=3&cursor=food-next',
            expect.objectContaining({
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            }),
        );
        expect(loader.items.value.map((entry) => entry.id)).toEqual([1, 2]);
        expect(loader.cursors.value.food).toBeNull();
        unmount();
    });

    it('loads optional supplies without automatically consuming them', async () => {
        vi.spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(page([item()]))
            .mockResolvedValueOnce(page([item({ id: 2, category: 'sports' })]));
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(
            () => option({ optional: ['sports'] }),
            selection,
        );

        await loader.load();

        expect(loader.items.value.map((entry) => entry.id)).toEqual([1, 2]);
        expect(selection).toEqual({ food: 1 });
        unmount();
    });

    it('loads optional inventory when a required category fails', async () => {
        const sports = item({ id: 2, category: 'sports' });
        vi.spyOn(globalThis, 'fetch')
            .mockRejectedValueOnce(new Error('Connection lost'))
            .mockResolvedValueOnce(page([sports]));
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(
            () => option({ optional: ['sports'] }),
            selection,
        );

        await loader.load();

        expect(loader.itemsFor('sports')).toEqual([sports]);
        expect(selection).toEqual({});
        unmount();
    });

    it('loads the next required page while the optional request is still pending', async () => {
        const pending = pendingResponse();
        const sports = item({ id: 3, category: 'sports' });
        const request = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(page([item()], 'food-next'))
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValueOnce(page([item({ id: 2 })]));
        const { loader, unmount } = mountLoader(
            () => option({ optional: ['sports'] }),
            {},
        );

        const initialLoad = loader.load();
        await new Promise<void>((resolve) => setTimeout(resolve, 0));
        await loader.load('food');
        expect(loader.itemsFor('food').map((entry) => entry.id)).toEqual([
            1, 2,
        ]);
        expect(request.mock.calls[1][1]?.signal?.aborted).toBe(false);

        pending.resolve(page([sports]));
        await initialLoad;
        expect(loader.itemsFor('sports')).toEqual([sports]);
        unmount();
    });

    it('retries the failed optional page without losing its current selection', async () => {
        const sports = item({ id: 2, category: 'sports' });
        const request = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(page([item()]))
            .mockResolvedValueOnce(page([sports], 'sports-next'))
            .mockRejectedValueOnce(new Error('Connection lost'))
            .mockResolvedValueOnce(page([item({ id: 3, category: 'sports' })]));
        const selection: CareItemSelection = {};
        const { loader, unmount } = mountLoader(
            () => option({ optional: ['sports'] }),
            selection,
        );

        await loader.load();
        selection.sports = 2;
        await loader.load('sports');
        await loader.load('sports');

        expect(request).toHaveBeenLastCalledWith(
            '/care-items?category=sports&uses=1&cursor=sports-next',
            expect.anything(),
        );
        expect(loader.itemsFor('sports').map((entry) => entry.id)).toEqual([
            2, 3,
        ]);
        expect(selection).toEqual({ food: 1, sports: 2 });
        unmount();
    });
});
