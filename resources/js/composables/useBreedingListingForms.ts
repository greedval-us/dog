import { useForm } from '@inertiajs/vue3';
import { computed, toRef, watch } from 'vue';
import { destroy, store } from '@/routes/breeding/listings';
import type {
    BreedingOwnListing,
    BreedingParent,
    BreedingSelection,
} from '@/types/breeding';
import type { ListingPriceWithDefault } from '@/types/pet-market';

export function useBreedingListingForms(
    props: {
        selection: BreedingSelection;
        ownListings: BreedingOwnListing[];
        listingPrice: ListingPriceWithDefault;
    },
    selectedDog: () => BreedingParent | undefined,
    blocked: () => boolean,
) {
    const selectedListing = computed(() =>
        props.ownListings.find(
            (offer) => offer.petId === props.selection.petId,
        ),
    );
    const initialPrice = () =>
        selectedListing.value?.price ?? props.listingPrice.default;
    const listingForm = useForm<{
        pet_id: number | null;
        price: number | string;
    }>({
        pet_id: props.selection.petId,
        price: initialPrice(),
    });
    const removeForm = useForm({});
    const price = toRef(listingForm, 'price');
    const priceError = computed(() => listingForm.errors.price);
    const publishing = computed(() => listingForm.processing);
    const processing = computed(
        () => listingForm.processing || removeForm.processing,
    );
    const listingErrors = computed(() =>
        Object.entries(listingForm.errors)
            .filter(
                ([key, value]) => key !== 'price' && typeof value === 'string',
            )
            .map(([, value]) => String(value)),
    );
    const removalErrors = computed(() =>
        Object.values(removeForm.errors).filter(
            (error): error is string => typeof error === 'string',
        ),
    );

    watch(
        () => props.selection.petId,
        () => {
            listingForm.price = initialPrice();
            listingForm.clearErrors();
        },
    );
    watch(
        () => props.selection,
        (selection) => {
            listingForm.pet_id = selection.petId;
        },
    );

    function publish() {
        const dog = selectedDog();
        if (blocked() || !dog || dog.sex !== 'male' || dog.reason) return;

        listingForm.pet_id = dog.id;
        listingForm.submit(store(), { preserveScroll: true });
    }

    function withdraw(listingId: number) {
        if (blocked()) return;

        removeForm.submit(destroy(listingId), { preserveScroll: true });
    }

    return {
        price,
        priceError,
        publishing,
        processing,
        listingErrors,
        removalErrors,
        publish,
        withdraw,
    };
}
