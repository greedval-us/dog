import { useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { purchaseShortfall } from '@/lib/purchaseAvailability';
import { purchase, update } from '@/routes/pets/appearance';
import type {
    AppearanceAsset,
    AssetCurrency,
    AssetKind,
    AssetPrice,
    PetAppearance,
} from '@/types/appearance';

export function usePetAppearanceCatalogue(props: {
    petId: number;
    appearance: PetAppearance;
}) {
    const { t, number } = useI18n();
    const page = usePage();
    const open = ref(false);
    const kind = ref<AssetKind>('portrait');
    const selectedId = ref<number | null>(null);
    const preferredCurrency = ref<AssetCurrency>('coins');
    const form = useForm<{
        asset_id: number | null;
        expected_price: number | null;
        expected_currency: AssetCurrency | null;
    }>({
        asset_id: null,
        expected_price: null,
        expected_currency: null,
    });
    const portraits = computed(() =>
        props.appearance.assets.filter(
            (asset) => asset.kind === 'portrait' && asset.unlocked,
        ),
    );
    const options = computed(() =>
        props.appearance.assets.filter((asset) => asset.kind === kind.value),
    );
    const selected = computed(() =>
        options.value.find((asset) => asset.id === selectedId.value),
    );
    const currency = computed({
        get: () =>
            selected.value?.prices.find(
                (price) => price.currency === preferredCurrency.value,
            )?.currency ??
            selected.value?.prices[0]?.currency ??
            null,
        set: (value: AssetCurrency | null) => {
            if (value) preferredCurrency.value = value;
            form.clearErrors();
        },
    });
    const selectedPrice = computed(() =>
        selected.value?.prices.find(
            (price) => price.currency === currency.value,
        ),
    );
    const appliedId = computed(() =>
        kind.value === 'portrait'
            ? props.appearance.portraitId
            : props.appearance.backgroundId,
    );
    function priceShortfall(price: AssetPrice): number {
        return purchaseShortfall(
            price.amount,
            Number(page.props.auth.user[price.currency]),
        );
    }
    const shortfall = computed(() =>
        selectedPrice.value ? priceShortfall(selectedPrice.value) : 0,
    );
    const actionReason = computed(() => {
        if (!selected.value) return t('Choose an appearance to continue.');
        if (selected.value.id === appliedId.value)
            return t('This appearance is already in use.');
        if (!selected.value.unlocked && !selectedPrice.value)
            return t('This appearance is currently unavailable.');
        if (!selected.value.unlocked && shortfall.value > 0)
            return t(
                currency.value === 'gems'
                    ? 'You need {amount} more gems.'
                    : 'You need {amount} more coins.',
                { amount: number(shortfall.value) },
            );
        return null;
    });

    function selectAsset(id: number | null) {
        selectedId.value = id;
        form.clearErrors();
    }

    function showCatalogue(assetKind: AssetKind) {
        kind.value = assetKind;
        selectAsset(appliedId.value);
        open.value = true;
    }

    function apply(asset: AppearanceAsset, price?: AssetPrice) {
        if (
            form.processing ||
            (!asset.unlocked && (!price || priceShortfall(price) > 0))
        )
            return;
        form.clearErrors();
        form.asset_id = asset.id;
        form.expected_price = price?.amount ?? null;
        form.expected_currency = price?.currency ?? null;
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                open.value = false;
            },
        };
        if (asset.unlocked) form.put(update.url(props.petId), options);
        else form.post(purchase.url(props.petId), options);
    }
    return {
        kind,
        open,
        form,
        options,
        portraits,
        selected,
        selectedId,
        selectedPrice,
        appliedId,
        actionReason,
        currency,
        apply,
        selectAsset,
        showCatalogue,
    };
}
