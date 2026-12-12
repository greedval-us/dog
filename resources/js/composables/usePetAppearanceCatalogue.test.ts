import { router } from '@inertiajs/vue3';
import { expect, it, vi } from 'vite-plus/test';
import { mountComposable } from '@/lib/testRenderer';
import type { AppearanceAsset } from '@/types/appearance';
import { usePetAppearanceCatalogue } from './usePetAppearanceCatalogue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({
        props: { locale: 'en', auth: { user: { coins: 10, gems: 5 } } },
    }),
}));

it('rechecks the balance and submits the price in the chosen currency', () => {
    const asset: AppearanceAsset = {
        id: 5,
        name: 'Park',
        kind: 'background',
        unlocked: false,
        prices: [
            { currency: 'coins', amount: 15 },
            { currency: 'gems', amount: 5 },
        ],
    };
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const { state, unmount } = mountComposable(() =>
        usePetAppearanceCatalogue({
            petId: 7,
            appearance: { assets: [asset], portraitId: 1, backgroundId: 2 },
        }),
    );
    try {
        state.showCatalogue('background');
        expect(state.selectedId.value).toBe(2);
        state.selectAsset(asset.id);
        expect(state.actionReason.value).toBe('You need 5 more coins.');
        state.apply(asset, state.selectedPrice.value);
        expect(post).not.toHaveBeenCalled();

        state.currency.value = 'gems';
        expect(state.actionReason.value).toBeNull();
        state.apply(asset, state.selectedPrice.value);
        expect(post).toHaveBeenCalledExactlyOnceWith(
            '/pets/7/appearance/purchases',
            { asset_id: 5, expected_price: 5, expected_currency: 'gems' },
            expect.objectContaining({ preserveScroll: true }),
        );
    } finally {
        unmount();
        post.mockRestore();
    }
});
