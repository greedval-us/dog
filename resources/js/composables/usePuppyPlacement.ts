import { useForm } from '@inertiajs/vue3';
import { computed, ref, shallowRef } from 'vue';
import { operationToken } from '@/lib/operationToken';
import { keep, surrender } from '@/routes/puppies';
import { store as list, destroy } from '@/routes/puppies/listing';
import type { Puppy } from '@/types/breeding';
import type { ListingPriceWithDefault } from '@/types/pet-market';

type Placement = 'keep' | 'list' | 'surrender';

export function usePuppyPlacement(
    props: {
        puppies: Puppy[];
        listingPrice: ListingPriceWithDefault;
        blocked: boolean;
        freeSlots: number;
    },
    moving: () => boolean,
) {
    const selectedId = shallowRef<number | null>(null);
    const selected = computed(() =>
        props.puppies.find((puppy) => puppy.id === selectedId.value),
    );
    const action = ref<Placement | null>(null);
    const keepForm = useForm({ name: '', operation_token: '' });
    const listForm = useForm({ price: props.listingPrice.default });
    const transferForm = useForm({});
    const withdrawForm = useForm({});
    const pending = computed(
        () =>
            moving() ||
            keepForm.processing ||
            listForm.processing ||
            transferForm.processing ||
            withdrawForm.processing,
    );
    const errors = computed(() =>
        [
            ...Object.values(keepForm.errors),
            ...Object.values(listForm.errors),
            ...Object.values(transferForm.errors),
        ].filter((error): error is string => typeof error === 'string'),
    );
    const withdrawErrors = computed(() =>
        Object.values(withdrawForm.errors).filter(
            (error): error is string => typeof error === 'string',
        ),
    );

    function open(puppy: Puppy, nextAction: Placement) {
        if (pending.value || props.blocked) return;
        selectedId.value = puppy.id;
        action.value = nextAction;
        keepForm.clearErrors();
        listForm.clearErrors();
        transferForm.clearErrors();
        keepForm.name = puppy.name;
        keepForm.operation_token =
            nextAction === 'keep' ? operationToken() : '';
        listForm.price = puppy.price ?? props.listingPrice.default;
    }
    function submit() {
        if (!selected.value || pending.value || props.blocked) return;
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                action.value = null;
            },
        };
        if (action.value === 'keep' && props.freeSlots > 0)
            keepForm.submit(keep(selected.value.id), options);
        else if (action.value === 'list')
            listForm.submit(list(selected.value.id), options);
        else if (action.value === 'surrender')
            transferForm.submit(surrender(selected.value.id), options);
    }

    function withdraw(puppy: Puppy) {
        if (pending.value || props.blocked || puppy.status !== 'listed') return;
        withdrawForm.submit(destroy(puppy.id), { preserveScroll: true });
    }

    return {
        selected,
        action,
        keepForm,
        listForm,
        pending,
        errors,
        withdrawErrors,
        open,
        submit,
        withdraw,
    };
}
