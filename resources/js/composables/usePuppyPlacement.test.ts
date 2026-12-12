import { router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import { expect, it, vi } from 'vite-plus/test';
import { mountComposable } from '@/lib/testRenderer';
import type { Puppy } from '@/types/breeding';
import { usePuppyPlacement } from './usePuppyPlacement';

it('checks current slot and litter availability before keeping a puppy', () => {
    const puppy: Puppy = {
        id: 7,
        name: 'Rey',
        ageMonths: 2,
        breed: 'Shepherd',
        breedCode: 'shepherd',
        illustration: null,
        sex: 'male',
        coatColor: 'black',
        coatLabel: 'Black',
        generation: 2,
        potentials: {
            endurance: 100,
            speed: 100,
            strength: 100,
            agility: 100,
            obedience: 100,
            intelligence: 100,
        },
        status: 'pending',
        price: null,
        expiresAt: '2026-10-20T12:00:00Z',
        seller: null,
        fatherId: 3,
        motherId: 4,
    };
    const props = reactive({
        puppies: [puppy],
        listingPrice: { min: 1, default: 10, max: 100 },
        blocked: false,
        freeSlots: 1,
    });
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    const { state, unmount } = mountComposable(() =>
        usePuppyPlacement(props, () => false),
    );
    try {
        state.open(puppy, 'keep');
        const token = state.keepForm.operation_token;
        expect(token).toBeTruthy();

        props.freeSlots = 0;
        state.submit();
        props.freeSlots = 1;
        props.puppies = [];
        state.submit();
        expect(post).not.toHaveBeenCalled();

        props.puppies = [puppy];
        state.submit();
        expect(post).toHaveBeenCalledExactlyOnceWith(
            '/puppies/7/keep',
            { name: 'Rey', operation_token: token },
            expect.objectContaining({ preserveScroll: true }),
        );
    } finally {
        unmount();
        post.mockRestore();
    }
});
