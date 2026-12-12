import { App, router } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h, reactive } from 'vue';
import type { Component, DefineComponent, Ref } from 'vue';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import Breeding from './Index.vue';
import PuppyMarket from '../puppies/Market.vue';
import MyPuppies from '../puppies/Index.vue';
import type { BreedingParent, Puppy } from '@/types/breeding';

const deadlineEvents = vi.hoisted(() => ({
    dates: [] as string[],
    props: [] as string[],
}));
vi.mock('@/composables/useDeadlineRefresh', async () => {
    const actual = await vi.importActual<
        typeof import('@/composables/useDeadlineRefresh')
    >('@/composables/useDeadlineRefresh');
    return {
        useDeadlineRefresh: (
            ...args: Parameters<typeof actual.useDeadlineRefresh>
        ) => {
            deadlineEvents.dates = args[1]();
            deadlineEvents.props = args[2];
            return actual.useDeadlineRefresh(...args);
        },
    };
});
afterEach(() => {
    vi.restoreAllMocks();
    deadlineEvents.dates = [];
    deadlineEvents.props = [];
});

function parentFixture(): BreedingParent {
    return {
        id: 1,
        name: 'Milo',
        sex: 'female',
        breed: 'pitbull',
        breedName: 'Pit bull',
        coatColor: 'black',
        coatColorLabel: 'Black',
        generation: 1,
        reason: null,
        cooldownUntil: null,
        stats: {
            endurance: { value: 90, potential: 100 },
            speed: { value: 90, potential: 100 },
            strength: { value: 90, potential: 100 },
            agility: { value: 90, potential: 100 },
            obedience: { value: 90, potential: 100 },
            intelligence: { value: 90, potential: 100 },
        },
    };
}
function puppyFixture(): Puppy {
    return {
        id: 9,
        fatherId: 4,
        motherId: 5,
        name: 'Puppy',
        ageMonths: 1,
        breed: 'Pit bull',
        breedCode: 'pitbull',
        illustration: null,
        sex: 'male',
        coatColor: 'blue',
        coatLabel: 'Blue',
        generation: 2,
        potentials: {
            endurance: 105,
            speed: 101,
            strength: 108,
            agility: 102,
            obedience: 106,
            intelligence: 107,
        },
        status: 'listed',
        price: 50,
        expiresAt: '2026-10-11T12:00:00Z',
        seller: { id: 25, name: 'Other player', username: 'other' },
    };
}
async function renderPage(
    component: Component,
    props: Record<string, unknown>,
    locale = 'en',
    coins = 0,
): Promise<string> {
    const pageProps = {
        ...(component === MyPuppies || component === PuppyMarket
            ? { parentTitles: {}, startingPercent: 20 }
            : {}),
        ...(component === MyPuppies
            ? { listingPrice: { min: 1, max: 1000000, default: 500 } }
            : {}),
        ...props,
    };
    const panel = defineComponent({
        setup: () => () => h(component, pageProps),
    });
    return renderToString(
        createSSRApp({
            render: () =>
                h(App, {
                    initialComponent: panel as DefineComponent,
                    initialPage: {
                        component: 'preview',
                        url: '/breeding',
                        version: 'test',
                        rescuedProps: [],
                        flash: {},
                        rememberedState: {},
                        props: {
                            locale,
                            errors: {},
                            auth: {
                                user: { id: 1, username: 'preview', coins },
                            },
                            ...props,
                        },
                    },
                }),
        }),
    );
}
function breedingFixture() {
    const mother = parentFixture();
    const father = {
        ...parentFixture(),
        id: 2,
        name: 'Leo',
        sex: 'male' as const,
    };
    return {
        serverNow: '2026-10-20T12:00:00Z',
        pregnancySeconds: 15,
        puppyDecisionDays: 3,
        cooldownSeconds: 15,
        breedingMinimumMonths: 18,
        breedingMaximumMonths: 120,
        breedingRules: {
            minLitterSize: 2,
            maxLitterSize: 5,
            startingPercent: 20,
            coatGenerations: 3,
            trainingThresholds: [70, 90],
            neutralPercent: 50,
            minBonusPercent: 3,
            maxBonusPercent: 5,
            maxPenaltyPercent: 15,
            variationPercent: 2,
        },
        access: { level: 5, requiredLevel: 5, allowed: true },
        dogs: [mother],
        ownListings: [],
        listingPrice: { min: 1, max: 1000000, default: 100 },
        listings: [
            { id: 1, price: 100, owner: { username: 'other' }, pet: father },
        ],
        partners: [],
        selection: { petId: 1, kind: 'listing', partnerId: 1 },
        preview: {
            father,
            mother,
            ranges: [{ stat: 'endurance', min: 103, max: 110 }],
            colors: [
                { code: 'blue', label: 'Blue', chance: 2, rare: true },
                { code: 'black', label: 'Black', chance: 98, rare: false },
            ],
            reason: null as string | null,
        },
        operationToken: '00000000-0000-4000-8000-000000000001',
        selectedPrice: 100,
        ownPair: false,
        listingPagination: { previousCursor: null, nextCursor: null },
    };
}

function applyDeadlineResponse(
    props: Record<string, unknown>,
    response: Record<string, unknown>,
): void {
    for (const key of deadlineEvents.props) {
        if (key in response) props[key] = response[key];
    }
}

it('refreshes the displayed charge with the current offer after a deadline reload', async () => {
    const props: Record<string, unknown> = breedingFixture();
    const fresh = {
        ...breedingFixture(),
        listings: [{ ...breedingFixture().listings[0], price: 200 }],
        selectedPrice: 200,
        operationToken: '00000000-0000-4000-8000-000000000002',
    };
    await renderPage(Breeding, props, 'en', 150);

    applyDeadlineResponse(props, fresh);
    const html = await renderPage(Breeding, props, 'en', 150);
    const beginPosition = html.indexOf('Begin breeding');
    const button = html.slice(
        html.lastIndexOf('<button', beginPosition),
        beginPosition,
    );

    expect(html).toContain('You need 50 more coins.');
    expect(button).toContain('disabled');
});

it('clears a withdrawn counterpart and refreshes own offers and pagination at a deadline', async () => {
    const props: Record<string, unknown> = breedingFixture();
    const fresh = {
        ...breedingFixture(),
        listings: [{ ...breedingFixture().listings[0], id: 2 }],
        selection: { petId: 1, kind: null, partnerId: null },
        preview: null,
        selectedPrice: 0,
        ownPair: false,
        ownListings: [{ id: 7, petId: 1, price: 250, isActive: true }],
        listingPagination: { previousCursor: null, nextCursor: 'fresh-offers' },
        operationToken: '00000000-0000-4000-8000-000000000002',
    };
    await renderPage(Breeding, props, 'en', 150);

    applyDeadlineResponse(props, fresh);
    const html = await renderPage(Breeding, props, 'en', 150);

    expect(html).not.toContain('Begin breeding');
    expect(html).toContain('cursor=fresh-offers');
    expect(html).not.toContain('partner=1');
    expect(html).toContain('Withdraw offer');
});

it.each([
    ['en', 'Breeding opens at level 5'],
    ['ru', 'Разведение открывается на 5 уровне'],
])('explains the level gate in %s', async (locale, message) => {
    const props = breedingFixture();
    props.access = { level: 1, requiredLevel: 5, allowed: false };

    const html = await renderPage(Breeding, props, locale);

    expect(html).toContain(message);
    expect(html).not.toContain('id="breeding-dog"');
});

it('shows genetic ranges and ancestry-aware coat chances before spending coins', async () => {
    const html = await renderPage(Breeding, breedingFixture());

    expect(html).toContain('103–110');
    expect(html).toContain('2%');
    expect(html).toContain('Rare');
    expect(html).toContain('known ancestors across 3 generations');
    expect(html).toContain('You need 100 more coins.');
});

it.each([
    ['en', '4–7 puppies', 'across 4 generations'],
    ['ru', '4–7 щенков', 'Число поколений в расчёте — 4'],
])(
    'uses the server’s litter and inheritance rules in %s',
    async (locale, litter, ancestry) => {
        const props = breedingFixture();
        props.breedingRules = {
            minLitterSize: 4,
            maxLitterSize: 7,
            startingPercent: 25,
            coatGenerations: 4,
            trainingThresholds: [55, 70, 85, 100],
            neutralPercent: 40,
            minBonusPercent: 6,
            maxBonusPercent: 8,
            maxPenaltyPercent: 12,
            variationPercent: 3,
        };

        const html = await renderPage(Breeding, props, locale);

        expect(html).toContain(litter);
        expect(html).toContain(ancestry);
        for (const value of [
            '25%',
            '55%, 70%, 85%, 100%',
            '40%',
            '6–8%',
            '12%',
            '±3%',
        ]) {
            expect(html).toContain(value);
        }
    },
);

it.each([
    ['en', 'arrives in 15 sec', 'breeding for 10 sec'],
    ['ru', 'Через 15 сек', 'разведения 10 сек'],
])(
    'describes the configured birth and repeat breeding timers in %s',
    async (locale, birth, rest) => {
        const html = await renderPage(
            Breeding,
            { ...breedingFixture(), cooldownSeconds: 10 },
            locale,
        );

        expect(html).toContain(birth);
        expect(html).toContain(rest);
    },
);

it('only offers publication for male dogs and retains withdrawal for existing offers', async () => {
    const props = {
        ...breedingFixture(),
        ownListings: [{ id: 9, petId: 2, price: 100, isActive: true }],
    };
    props.dogs.push({ ...parentFixture(), id: 2, name: 'Leo', sex: 'male' });

    const femaleHtml = await renderPage(Breeding, props);
    const maleHtml = await renderPage(Breeding, {
        ...props,
        selection: { petId: 2, kind: null, partnerId: null },
        preview: null,
    });

    expect(femaleHtml).toContain(
        'Select a male dog to publish a breeding offer.',
    );
    expect(femaleHtml).not.toContain('id="breeding-price"');
    expect(femaleHtml).not.toContain('Publish or update offer');
    expect(femaleHtml).toContain('Withdraw offer');
    expect(maleHtml).toContain('id="breeding-price"');
    expect(maleHtml).toContain('Publish or update offer');
});

it('uses the server price range and suggested fee for a new breeding offer', async () => {
    const html = await renderPage(Breeding, {
        ...breedingFixture(),
        dogs: [{ ...parentFixture(), sex: 'male' }],
        listingPrice: { min: 25, max: 875, default: 135 },
    });

    const input = html.match(/<input[^>]*id="breeding-price"[^>]*>/)?.[0];
    expect(input).toContain('min="25"');
    expect(input).toContain('max="875"');
    expect(input).toContain('value="135"');
});

it('loads the saved fee when editing a male dog’s breeding offer', async () => {
    const father = { ...parentFixture(), sex: 'male' as const };

    const html = await renderPage(Breeding, {
        ...breedingFixture(),
        dogs: [father],
        ownListings: [{ id: 9, petId: 1, price: 725, isActive: true }],
    });

    expect(html).toMatch(/<input[^>]*id="breeding-price"[^>]*value="725"/);
});

it.each(['listing', 'partner'] as const)(
    'allows viewing a %s forecast while a parent is resting but blocks breeding',
    async (kind) => {
        const props = breedingFixture();
        props.dogs[0].reason = 'breeding.errors.cooldown';
        props.preview.reason = 'breeding.errors.cooldown';

        const html = await renderPage(Breeding, {
            ...props,
            partners: kind === 'partner' ? [props.listings[0]] : [],
            listings: kind === 'listing' ? props.listings : [],
            selection: { petId: 1, kind, partnerId: 1 },
        });
        const selectionPosition = html.indexOf('Selected partner');
        const selectionButton = html.slice(
            html.lastIndexOf('<button', selectionPosition),
            selectionPosition,
        );
        const beginPosition = html.indexOf('Begin breeding');
        const beginButton = html.slice(
            html.lastIndexOf('<button', beginPosition),
            beginPosition,
        );

        expect(selectionButton).not.toContain('disabled');
        expect(beginButton).toContain('disabled');
        expect(html).toContain('This dog is resting from breeding.');
    },
);

it('preserves the selected pair while moving between breeding offer pages', async () => {
    const html = await renderPage(Breeding, {
        ...breedingFixture(),
        listingPagination: { previousCursor: null, nextCursor: 'next-offers' },
    });

    expect(html).toContain('aria-label="Breeding offer pages"');
    expect(html).toContain('pet=1');
    expect(html).toContain('kind=listing');
    expect(html).toContain('partner=1');
    expect(html).toContain('cursor=next-offers');
});

it('allows an own-parent pairing with zero coins despite a quoted listing fee', async () => {
    const html = await renderPage(Breeding, {
        ...breedingFixture(),
        ownPair: true,
        selectedPrice: 0,
    });
    const beginPosition = html.indexOf('Begin breeding');
    const button = html.slice(
        html.lastIndexOf('<button', beginPosition),
        beginPosition,
    );

    expect(html).toContain(
        'Both parents belong to you. No breeding fee is charged.',
    );
    expect(html).not.toContain('You need 100 more coins.');
    expect(button).not.toContain('disabled');
});

it('blocks buying one’s own puppy and links to its management page', async () => {
    const puppy = puppyFixture();
    puppy.seller = { id: 1, name: 'Player', username: 'renamed' };

    const html = await renderPage(
        PuppyMarket,
        {
            serverNow: '2026-10-20T12:00:00Z',
            puppies: [puppy],
            source: 'players',
            freeSlots: 1,
            blocked: false,
            kennelPrice: 500,
            pagination: { previousCursor: null, nextCursor: null },
        },
        'en',
        1000,
    );

    expect(html).toContain('This puppy already belongs to you.');
    expect(html).toContain('href="/puppies"');
    expect(html).toMatch(/<button[^>]*disabled/);
});

it('does not treat a player offer with a missing seller as a kennel purchase', async () => {
    const html = await renderPage(
        PuppyMarket,
        {
            serverNow: '2026-10-20T12:00:00Z',
            puppies: [{ ...puppyFixture(), seller: null, price: 500 }],
            source: 'players',
            freeSlots: 1,
            blocked: false,
            kennelPrice: 500,
            pagination: { previousCursor: null, nextCursor: null },
        },
        'en',
        1000,
    );

    expect(html).toContain('This puppy is no longer available to purchase.');
    expect(html).toMatch(/<button[^>]*disabled/);
});

it('shows the exact purchase shortfall and omits deadlines for kennel puppies', async () => {
    const puppy = puppyFixture();
    puppy.status = 'kennel';
    puppy.ageMonths = 121;
    puppy.price = null;
    puppy.seller = null;

    const html = await renderPage(
        PuppyMarket,
        {
            serverNow: '2026-10-20T12:00:00Z',
            puppies: [puppy],
            source: 'kennel',
            freeSlots: 1,
            blocked: false,
            kennelPrice: 500,
            pagination: { previousCursor: null, nextCursor: null },
        },
        'en',
        300,
    );

    expect(html).toContain('You need 200 more coins.');
    expect(html).not.toContain('Decision deadline');
    expect(html).toContain('Waiting for a home at the kennel');
    expect(html).toContain('Age: 10 years 1 month');
});

it.each([
    ['ru', 3, 'Реши за 3 дня'],
    ['en', 1, 'Decide within 1 day'],
] as const)(
    'uses the configured decision window in %s',
    async (locale, days, label) => {
        const html = await renderPage(
            MyPuppies,
            {
                serverNow: '2026-10-20T12:00:00Z',
                puppyDecisionDays: days,
                puppies: [],
                pregnancies: [],
                freeSlots: 1,
                blocked: false,
                parentId: null,
                pagination: { previousCursor: null, nextCursor: null },
            },
            locale,
        );

        expect(html).toContain(label);
    },
);

it('displays the shared titles of both parents for each sibling', async () => {
    const puppy = puppyFixture();
    const award = { discipline: 'agility', frequency: 'daily' };
    const html = await renderPage(MyPuppies, {
        serverNow: '2026-10-20T12:00:00Z',
        puppyDecisionDays: 3,
        puppies: [puppy, { ...puppy, id: 10 }],
        startingPercent: 24,
        parentTitles: {
            [puppy.fatherId]: [{ ...award, name: 'Father trophy' }],
            [puppy.motherId]: [{ ...award, name: 'Mother trophy' }],
        },
        pregnancies: [],
        freeSlots: 1,
        blocked: false,
        parentId: null,
        pagination: { previousCursor: null, nextCursor: null },
    });

    expect(html.match(/Father trophy/g)).toHaveLength(2);
    expect(html.match(/Mother trophy/g)).toHaveLength(2);
    expect(html.match(/24% of genetic potential/g)).toHaveLength(2);
});

it('preserves a parent filter in pagination and blocks keeping puppies with no free slot', async () => {
    const html = await renderPage(MyPuppies, {
        serverNow: '2026-10-20T12:00:00Z',
        puppyDecisionDays: 3,
        puppies: [puppyFixture()],
        pregnancies: [],
        freeSlots: 0,
        blocked: false,
        parentId: 4,
        pagination: { previousCursor: null, nextCursor: 'next-page' },
    });

    expect(html).toContain('parent=4');
    expect(html).toContain('A free dog slot is needed to keep a puppy.');
    expect(html).toMatch(/<button[^>]*disabled/);
});

it('shows a second-level countdown for a pending birth', async () => {
    const html = await renderPage(MyPuppies, {
        serverNow: '2026-10-20T12:00:00Z',
        puppyDecisionDays: 3,
        puppies: [],
        pregnancies: [
            {
                id: 1,
                fatherName: 'Leo',
                motherName: 'Milo',
                dueAt: '2026-10-20T12:00:15Z',
            },
        ],
        freeSlots: 0,
        blocked: false,
        parentId: null,
        pagination: { previousCursor: null, nextCursor: null },
    });

    expect(html).toContain('Puppies arrive in 15 sec');
});

it('refreshes waiting puppies at their decision deadlines as well as pending births', async () => {
    const puppy = puppyFixture();
    await renderPage(MyPuppies, {
        serverNow: '2026-10-20T12:00:00Z',
        puppyDecisionDays: 3,
        puppies: [puppy],
        pregnancies: [
            {
                id: 1,
                fatherName: 'Leo',
                motherName: 'Milo',
                dueAt: '2026-10-20T12:00:15Z',
            },
        ],
        freeSlots: 1,
        blocked: false,
        parentId: null,
        pagination: { previousCursor: null, nextCursor: null },
    });

    expect(deadlineEvents.dates).toContain(puppy.expiresAt);
    expect(deadlineEvents.dates).toContain('2026-10-20T12:00:15Z');
});

it('refreshes player puppy offers at the decision deadline', async () => {
    const puppy = puppyFixture();
    const html = await renderPage(PuppyMarket, {
        startingPercent: 22,
        serverNow: '2026-10-20T12:00:00Z',
        puppies: [puppy],
        source: 'players',
        freeSlots: 1,
        blocked: false,
        kennelPrice: 500,
        pagination: { previousCursor: null, nextCursor: null },
    });

    expect(html).toContain('22% of genetic potential');
    expect(deadlineEvents.dates).toContain(puppy.expiresAt);
    expect(deadlineEvents.props).toEqual([
        'puppies',
        'parentTitles',
        'startingPercent',
        'freeSlots',
        'blocked',
        'pagination',
        'serverNow',
    ]);
});

it('keeps kennel puppy offers available without a player decision deadline', async () => {
    const puppy = { ...puppyFixture(), status: 'kennel' as const };
    await renderPage(PuppyMarket, {
        serverNow: '2026-10-20T12:00:00Z',
        puppies: [puppy],
        source: 'kennel',
        freeSlots: 1,
        blocked: false,
        kennelPrice: 500,
        pagination: { previousCursor: null, nextCursor: null },
    });

    expect(deadlineEvents.dates).toEqual([]);
});

it('removes the selected market puppy when its offer disappears during a refresh', async () => {
    const puppy = puppyFixture();
    const puppies = reactive([puppy]);
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    let selection!: {
        choose: (puppy: Puppy) => void;
        buy: () => void;
        form: { expected_seller_id: number | null };
        selected: Ref<Puppy | null | undefined>;
    };
    const setup = PuppyMarket.setup!;
    vi.spyOn(PuppyMarket, 'setup').mockImplementation((props, context) => {
        const state = setup(props, context);
        selection = state as unknown as typeof selection;
        return state;
    });
    await renderPage(
        PuppyMarket,
        {
            serverNow: '2026-10-20T12:00:00Z',
            puppies,
            source: 'players',
            freeSlots: 1,
            blocked: false,
            kennelPrice: 500,
            pagination: { previousCursor: null, nextCursor: null },
        },
        'en',
        1000,
    );
    selection.choose(puppy);
    expect(selection.selected.value?.id).toBe(puppy.id);
    expect(selection.form.expected_seller_id).toBe(25);

    puppies.splice(0);
    selection.buy();

    expect(selection.selected.value).toBeFalsy();
    expect(post).not.toHaveBeenCalled();
});

it('removes a puppy selected for keeping when the decision deadline refresh removes it', async () => {
    const puppy = puppyFixture();
    const puppies = reactive([puppy]);
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    let selection!: {
        open: (puppy: Puppy, action: 'keep') => void;
        submit: () => void;
        selected: Ref<Puppy | null | undefined>;
    };
    const setup = MyPuppies.setup!;
    vi.spyOn(MyPuppies, 'setup').mockImplementation((props, context) => {
        const state = setup(props, context);
        selection = state as unknown as typeof selection;
        return state;
    });
    await renderPage(MyPuppies, {
        serverNow: '2026-10-20T12:00:00Z',
        puppyDecisionDays: 3,
        puppies,
        pregnancies: [],
        freeSlots: 1,
        blocked: false,
        parentId: null,
        pagination: { previousCursor: null, nextCursor: null },
    });
    selection.open(puppy, 'keep');
    expect(selection.selected.value?.id).toBe(puppy.id);

    puppies.splice(0);
    selection.submit();

    expect(selection.selected.value).toBeFalsy();
    expect(post).not.toHaveBeenCalled();
});
