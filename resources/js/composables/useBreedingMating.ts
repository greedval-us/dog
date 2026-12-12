import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useBreedingMessages } from '@/composables/useBreedingMessages';
import { useI18n } from '@/composables/useI18n';
import { careDuration } from '@/lib/petCarePresentation';
import { purchaseShortfall } from '@/lib/purchaseAvailability';
import { store } from '@/routes/breeding';
import type {
    BreedingForecast,
    BreedingParent,
    BreedingRules,
    BreedingSelection,
} from '@/types/breeding';

export function useBreedingMating(
    props: {
        selection: BreedingSelection;
        preview: BreedingForecast | null;
        operationToken: string;
        selectedPrice?: number;
        ownPair?: boolean;
        pregnancySeconds: number;
        cooldownSeconds: number;
        breedingRules: BreedingRules;
    },
    selectedDog: () => BreedingParent | undefined,
    offerPrice: () => number,
    blocked: () => boolean,
) {
    const { t, number } = useI18n();
    const { reason } = useBreedingMessages();
    const page = usePage();
    const confirmOpen = ref(false);
    const form = useForm({
        pet_id: props.selection.petId,
        kind: props.selection.kind,
        partner_id: props.selection.partnerId,
        expected_price: 0,
        operation_token: props.operationToken,
    });

    const breedingTiming = computed(() =>
        t(
            'A litter of {min}–{max} puppies arrives in {pregnancy}. The father’s owner gets one random puppy and the mother’s owner gets the rest. Both parents rest from breeding for {cooldown}.',
            {
                min: number(props.breedingRules.minLitterSize),
                max: number(props.breedingRules.maxLitterSize),
                pregnancy: careDuration(props.pregnancySeconds, t),
                cooldown: careDuration(props.cooldownSeconds, t),
            },
        ),
    );
    const ownPair = computed(
        () => props.ownPair ?? props.preview?.ownPair ?? false,
    );
    const chargedPrice = computed(
        () => props.selectedPrice ?? (ownPair.value ? 0 : offerPrice()),
    );
    const shortfall = computed(() =>
        purchaseShortfall(
            chargedPrice.value,
            Number(page.props.auth.user.coins),
        ),
    );
    const actionReason = computed(
        () =>
            reason(props.preview?.reason ?? selectedDog()?.reason ?? null) ??
            (shortfall.value > 0
                ? t('You need {amount} more coins.', {
                      amount: number(shortfall.value),
                  })
                : null),
    );
    const errors = computed(() => Object.values(form.errors));
    const processing = computed(() => form.processing);

    watch(
        () => props.selection,
        (selection) => {
            form.pet_id = selection.petId;
            form.kind = selection.kind;
            form.partner_id = selection.partnerId;
            form.operation_token = props.operationToken;
            confirmOpen.value = false;
        },
    );

    function mate() {
        if (blocked() || actionReason.value || !props.preview) return;

        form.expected_price = offerPrice();
        form.operation_token = props.operationToken;
        form.submit(store(), {
            preserveScroll: true,
            onSuccess: () => {
                confirmOpen.value = false;
            },
        });
    }

    return {
        confirmOpen,
        breedingTiming,
        ownPair,
        chargedPrice,
        actionReason,
        errors,
        processing,
        mate,
    };
}
