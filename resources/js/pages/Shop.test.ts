import { App } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h } from 'vue';
import type { DefineComponent } from 'vue';
import { expect, it, vi } from 'vite-plus/test';
import Shop from './Shop.vue';
import type { ShopOffer } from '@/types/shop';

vi.mock('@/components/CategoryTabs.vue', () => ({
    default: defineComponent({
        emits: ['start'],
        setup(_, { emit }) {
            emit('start');
            return () => h('nav');
        },
    }),
}));

function renderShop(locale: string, offers: ShopOffer[] = []) {
    const panel = defineComponent({
        setup: () => () =>
            h(Shop, {
                categories: [{ id: 1, code: 'food', name: 'Food' }],
                offers,
                selectedCategory: null,
                purchaseToken: 'purchase-token',
                inventoryCount: 0,
                nextCursor: null,
                previousCursor: null,
            }),
    });

    return renderToString(
        createSSRApp({
            render: () =>
                h(App, {
                    initialComponent: panel as DefineComponent,
                    initialPage: {
                        component: 'Shop',
                        url: '/shop',
                        version: 'test',
                        rescuedProps: [],
                        flash: {},
                        rememberedState: {},
                        props: {
                            locale,
                            errors: {},
                            auth: { user: { username: 'player', coins: 200 } },
                        },
                    },
                }),
        }),
    );
}

const exampleOffer: ShopOffer = {
    id: 1,
    itemId: 1,
    name: 'Test meal',
    description: '',
    category: 'Food',
    categoryCode: 'food',
    imageUrl: null,
    quality: 3,
    usageLimit: 5,
    bonuses: {},
    grantedEffects: [],
    risks: [],
    characteristics: {},
    currency: 'coins',
    price: 100,
    stock: 4,
    owned: 0,
};

it('blocks checkout for the previous offer when a category visit starts', async () => {
    const html = await renderShop('en', [exampleOffer]);

    expect(html).toContain('Loading…');
    expect(html).toMatch(/<button[^>]*type="submit"[^>]*disabled/);
    expect(html).not.toContain('Purchasing…');
});

it.each([
    ['en', 'Satiety +7 p.p.', 'Bond +2 p.p.'],
    ['ru', 'Сытость +7 п.п.', 'Привязанность +2 п.п.'],
])(
    'shows immediate bonuses on an item card (%s)',
    async (locale, satietyBonus, bondBonus) => {
        const html = await renderShop(locale, [
            { ...exampleOffer, bonuses: { satiety: 7, bond: 2 } },
        ]);
        const card = html.match(
            /<button[^>]*aria-label="[^"]*Test meal"[^>]*>[\s\S]*?<\/button>/,
        )?.[0];

        expect(card).toContain(satietyBonus);
        expect(card).toContain(bondBonus);
    },
);

it.each([
    ['en', 'Buy a dog'],
    ['ru', 'Купить собаку'],
])(
    'links to the dog kennel when the shop is empty (%s)',
    async (locale, label) => {
        const html = await renderShop(locale);

        expect(html).toMatch(
            new RegExp(`<a[^>]*href="/kennel"[^>]*>[^]*?${label}[^]*?</a>`),
        );
    },
);
