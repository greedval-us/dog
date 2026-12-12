import { router } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import PetCareDialog from './PetCareDialog.vue';
import type { PlayerPet } from '@/types/pet';
import type {
    CareCategory,
    CareItem,
    CareOption,
    PetCare,
} from '@/types/pet-care';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { locale: 'en' } }),
}));
vi.mock('@/components/ui/dialog', () => {
    const container = defineComponent({
        inheritAttrs: false,
        setup:
            (_props, { slots }) =>
            () =>
                slots.default?.(),
    });
    return {
        Dialog: container,
        DialogContent: container,
        DialogDescription: container,
        DialogHeader: container,
        DialogTitle: container,
    };
});
afterEach(() => vi.restoreAllMocks());

const pet: PlayerPet = {
    id: 7,
    name: 'Rey',
    breed: 'Shepherd',
    sex: 'male',
    coatColor: 'black',
    size: 'large',
    generation: 1,
    description: null,
    bornAt: '2026-10-02T12:00:00Z',
    age: { months: 18, years: 1, remainingMonths: 6, stage: 'adult' },
    isPurebred: true,
    isFavorite: false,
    hasPedigree: false,
    lifecycle: {
        status: 'active',
        archivedAt: null,
        canRetire: false,
        retirementEligibleAt: '2027-01-06T12:00:00Z',
        automaticRetirementAt: '2027-01-30T12:00:00Z',
    },
    traits: [],
    states: {
        health: 100,
        energy: 50,
        satiety: 100,
        hydration: 100,
        mood: 100,
        cleanliness: 100,
        bond: 100,
    },
    energy: { value: 50, maximum: 100 },
    stats: {
        endurance: { value: 20, potential: 100 },
        speed: { value: 20, potential: 100 },
        strength: { value: 20, potential: 100 },
        agility: { value: 20, potential: 100 },
        obedience: { value: 20, potential: 100 },
        intelligence: { value: 20, potential: 100 },
    },
};

function careFixture(option: Partial<CareOption> = {}): PetCare {
    return {
        token: 'care-operation',
        modifierKeys: [],
        limits: {
            minimumModifier: -50,
            maximumModifier: 50,
            maximumItemBonus: 30,
            minimumTrainingNeed: 50,
        },
        buffs: [],
        debuffs: [],
        recentIncidents: [],
        serverNow: '2026-10-20T12:00:00Z',
        blocked: false,
        busy: false,
        working: false,
        cooldowns: {},
        active: null,
        options: [
            {
                id: 'short_sleep',
                group: 'sleep',
                label: 'Short sleep',
                duration: 5,
                cooldown: 5,
                energy: 0,
                baseEnergy: 0,
                grantedEffects: [],
                statusRecovery: {},
                optional: [],
                requirements: [],
                uses: {},
                effects: { energy: 10 },
                reason: null,
                reasonCode: null,
                gainsByQuality: {},
                ...option,
            },
        ],
    };
}

async function renderDialog(care: PetCare) {
    const option = care.options[0];
    const props = {
        pet,
        care,
        group: option.group,
        variant: option.id,
        now: Date.parse(care.serverNow),
        busyMessage: '',
        open: true,
    };
    type DialogSetup = {
        chooseVariant: (id: string) => void;
        start: () => void;
        loadItems: (category: CareCategory) => Promise<void>;
    };
    let state: DialogSetup;
    const component = Object.assign({}, PetCareDialog, {
        setup: (
            props: Parameters<NonNullable<typeof PetCareDialog.setup>>[0],
            context: Parameters<NonNullable<typeof PetCareDialog.setup>>[1],
        ) => {
            if (!state) {
                state = PetCareDialog.setup!(
                    props,
                    context,
                ) as unknown as DialogSetup;
                state.chooseVariant(option.id);
            }
            return state;
        },
    });
    function snapshot() {
        return renderToString(
            createSSRApp({ render: () => h(component, props) }),
        );
    }
    await snapshot();

    return {
        snapshot,
        submit: () => state.start(),
        retry: (category: CareCategory) => state.loadItems(category),
    };
}
function flushRequests() {
    return new Promise<void>((resolve) => setTimeout(resolve, 0));
}

const enabledStartButton =
    /<button(?=[^>]*type="submit")(?![^>]*\bdisabled\b)[^>]*>/;
const disabledStartButton = /<button[^>]*type="submit"[^>]*\bdisabled\b/;

function page(category?: CareCategory, id = 1): Response {
    const items: CareItem[] = category
        ? [
              {
                  id,
                  category,
                  name: 'Supply',
                  quality: 5,
                  imageUrl: null,
                  remainingUses: 10,
                  bonuses: {},
                  grantedEffects: [],
                  risks: [],
                  bonus: {},
              },
          ]
        : [];
    return Response.json({ items, nextCursor: null });
}

it('refreshes home options when a player starts care without marking the action as background', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const dialog = await renderDialog(careFixture());
    dialog.submit();

    expect(post).toHaveBeenCalledExactlyOnceWith(
        '/pets/7/care',
        { variant: 'short_sleep', token: 'care-operation', items: {} },
        expect.objectContaining({
            only: ['pet', 'care', 'skills', 'ownership'],
        }),
    );
    expect(post.mock.calls[0][2]?.headers).toBeUndefined();
});

it('shows the category code for supplies without a translated label', async () => {
    vi.spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(page('food'))
        .mockResolvedValueOnce(page('treats', 2));
    const dialog = await renderDialog(
        careFixture({
            group: 'feed',
            id: 'meal',
            requirements: ['food'],
            optional: ['treats'],
        }),
    );
    await flushRequests();

    const html = await dialog.snapshot();
    expect(html).toContain('Food</label>');
    expect(html).toContain('treats</label>');
    expect(html).toMatch(enabledStartButton);
});

it('starts care with the required item when an optional supply request fails', async () => {
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    let reject!: (error: Error) => void;
    const pending = new Promise<Response>((_resolve, fail) => {
        reject = fail;
    });
    const request = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(page('food'))
        .mockReturnValueOnce(pending)
        .mockResolvedValueOnce(page('sports', 2));
    const dialog = await renderDialog(
        careFixture({
            group: 'feed',
            id: 'meal',
            requirements: ['food'],
            optional: ['sports'],
        }),
    );
    await flushRequests();

    expect(await dialog.snapshot()).toMatch(enabledStartButton);
    reject(new Error('Connection lost'));
    await flushRequests();

    const html = await dialog.snapshot();
    expect(html).toMatch(enabledStartButton);
    expect(html).not.toMatch(/<button[^>]*type="submit"[^>]*aria-describedby/);
    expect(html).toMatch(/role="alert"[^>]*>.*Sports equipment.*Retry/);
    dialog.submit();
    expect(post).toHaveBeenCalledWith(
        '/pets/7/care',
        { variant: 'meal', token: 'care-operation', items: { food: 1 } },
        expect.anything(),
    );

    await dialog.retry('sports');
    expect(await dialog.snapshot()).not.toContain('role="alert"');
    expect(request).toHaveBeenLastCalledWith(
        '/care-items?category=sports&uses=1',
        expect.anything(),
    );
});

it('keeps start available while optional-only supplies load and if they fail', async () => {
    let reject!: (error: Error) => void;
    const pending = new Promise<Response>((_resolve, fail) => {
        reject = fail;
    });
    vi.spyOn(globalThis, 'fetch').mockReturnValue(pending);
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const dialog = await renderDialog(careFixture({ optional: ['clothing'] }));

    expect(await dialog.snapshot()).toMatch(enabledStartButton);
    dialog.submit();
    expect(post).toHaveBeenCalledOnce();

    reject(new Error('Connection lost'));
    await flushRequests();
    const html = await dialog.snapshot();
    expect(html).toMatch(enabledStartButton);
    expect(html).toContain('role="alert"');
});

it('keeps start blocked while required supplies load, fail, or resolve without a suitable item', async () => {
    let reject!: (error: Error) => void;
    const pending = new Promise<Response>((_resolve, fail) => {
        reject = fail;
    });
    vi.spyOn(globalThis, 'fetch')
        .mockReturnValueOnce(pending)
        .mockRejectedValueOnce(new Error('Optional category unavailable'))
        .mockResolvedValueOnce(page());
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const dialog = await renderDialog(
        careFixture({ requirements: ['food'], optional: ['sports'] }),
    );

    let html = await dialog.snapshot();
    expect(html).toMatch(disabledStartButton);
    expect(html).toContain('Loading supplies');
    reject(new Error('Required category unavailable'));
    await flushRequests();

    html = await dialog.snapshot();
    expect(html).toMatch(disabledStartButton);
    expect(html.match(/role="alert"/g)).toHaveLength(2);
    await dialog.retry('food');

    html = await dialog.snapshot();
    expect(html).toMatch(disabledStartButton);
    expect(html.match(/role="alert"/g)).toHaveLength(1);
    expect(html).toContain('Visit the shop');
    dialog.submit();
    expect(post).not.toHaveBeenCalled();
});
