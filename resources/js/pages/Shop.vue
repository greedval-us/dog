<script setup lang="ts">
import QuestHintSlot from '@/components/QuestHintSlot.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { House, LoaderCircle, Package } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import CategoryTabs from '@/components/CategoryTabs.vue';
import CursorPagination from '@/components/CursorPagination.vue';
import Heading from '@/components/Heading.vue';
import HelpHint from '@/components/HelpHint.vue';
import ShopOfferCard from '@/components/ShopOfferCard.vue';
import { shopPurchaseRestriction } from '@/lib/purchaseAvailability';
import ShopPurchasePanel from '@/components/ShopPurchasePanel.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useI18n } from '@/composables/useI18n';
import { index, store } from '@/routes/shop';
import { index as inventory } from '@/routes/inventory';
import { index as kennel } from '@/routes/kennel';
import type { ShopCategory, ShopOffer } from '@/types/shop';

const props = defineProps<{
    categories: ShopCategory[];
    offers: ShopOffer[];
    selectedCategory: number | null;
    purchaseToken: string;
    inventoryCount: number;
    nextCursor: string | null;
    previousCursor: string | null;
}>();
const { t, number } = useI18n();
const selectedId = ref<number | null>(props.offers[0]?.id ?? null);
const selectedOffer = computed(
    () =>
        props.offers.find((offer) => offer.id === selectedId.value) ??
        props.offers[0],
);
const categoryName = computed(
    () =>
        props.categories.find(
            (category) => category.id === props.selectedCategory,
        )?.name ?? t('All items'),
);
const compact = useMediaQuery('(max-width: 900px)', { ssrWidth: 1440 });
const detailsOpen = ref(false);
const selectedButton = ref<HTMLElement | null>(null);
const page = usePage();
const purchaseForm = useForm({ purchase_token: props.purchaseToken });
const purchasing = computed(() => purchaseForm.processing);
const purchaseError = computed(() =>
    Object.values(purchaseForm.errors).join(' '),
);
const purchasedId = ref<number | null>(null);
watch(
    () => selectedOffer.value?.id,
    () => purchaseForm.clearErrors(),
);
const loading = ref(false);
const categoryLink = (category: number | null) =>
    index.url({ query: { category } });
const pageLink = (cursor: string) =>
    index.url({ query: { category: props.selectedCategory, cursor } });

function select(offer: ShopOffer, button: HTMLButtonElement) {
    if (purchasing.value) return;
    selectedButton.value = button;
    selectedId.value = offer.id;
    detailsOpen.value = true;
}

function toggleDetails(open: boolean) {
    if (!purchasing.value) detailsOpen.value = open;
}

function restoreFocus(event: Event) {
    event.preventDefault();
    selectedButton.value?.focus();
}

function refresh() {
    if (purchasing.value || loading.value) return;
    router.reload({
        onStart: () => {
            loading.value = true;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}

function buy() {
    const offer = selectedOffer.value;
    if (
        !offer ||
        purchasing.value ||
        loading.value ||
        shopPurchaseRestriction(offer, Number(page.props.auth.user.coins))
    )
        return;
    purchaseForm
        .transform(({ purchase_token }) => ({
            offer_id: offer.id,
            item_id: offer.itemId,
            expected_currency: offer.currency,
            expected_price: offer.price,
            purchase_token,
        }))
        .submit(store(), {
            preserveScroll: true,
            onSuccess: () => {
                purchasedId.value = offer.id;
                purchaseForm.purchase_token = props.purchaseToken;
            },
        });
}
</script>

<template>
    <div class="shop-page">
        <Head :title="t('Shop')" />
        <div class="shop-heading">
            <div class="page-heading-with-help">
                <Heading :title="t('Shop')" />
                <HelpHint
                    :text="
                        t(
                            'Food, toys and everyday essentials for your friend.',
                        ) +
                        ' ' +
                        t('Purchases with coins only')
                    "
                />
            </div>
            <div class="shop-heading-actions">
                <Button as-child variant="secondary">
                    <Link :href="kennel()">
                        <House :size="18" aria-hidden="true" />
                        {{ t('Buy a dog') }}
                    </Link>
                </Button>
                <Link :href="inventory()" class="shop-inventory-count">
                    <Package :size="20" aria-hidden="true" />
                    {{
                        t('Items in inventory: {count}', {
                            count: number(inventoryCount),
                        })
                    }}
                </Link>
            </div>
        </div>

        <QuestHintSlot anchors="quest-shop" />
        <CategoryTabs
            id="quest-shop"
            :categories="categories"
            :selected-category="selectedCategory"
            :category-link="categoryLink"
            :label="t('Item categories')"
            :all-label="t('All items')"
            :disabled="purchasing || loading"
            @start="loading = true"
            @finish="loading = false"
        />

        <div
            class="shop-layout"
            :class="{ 'is-loading': loading }"
            :aria-busy="loading"
        >
            <section class="shop-catalogue" :aria-label="categoryName">
                <div class="shop-section-heading">
                    <h2>{{ categoryName }}</h2>
                    <span class="catalogue-status" aria-live="polite">
                        <LoaderCircle
                            v-if="loading"
                            class="busy-spinner"
                            :size="15"
                            aria-hidden="true"
                        />{{
                            loading
                                ? t('Loading…')
                                : t('Shown: {count}', {
                                      count: number(offers.length),
                                  })
                        }}</span
                    >
                </div>
                <TransitionGroup
                    v-if="offers.length"
                    name="catalogue-card"
                    tag="div"
                    class="shop-grid"
                    appear
                >
                    <ShopOfferCard
                        v-for="offer in offers"
                        :key="offer.id"
                        :offer="offer"
                        :selected="selectedOffer?.id === offer.id"
                        :disabled="purchasing || loading"
                        @select="select(offer, $event)"
                    />
                </TransitionGroup>
                <SurfaceCard v-else class="shop-empty">
                    <Package
                        :size="42"
                        :stroke-width="1.25"
                        aria-hidden="true"
                    />
                    <h3>{{ t('No items here yet') }}</h3>
                    <p>{{ t('Check another category or come back later.') }}</p>
                    <Button
                        v-if="selectedCategory !== null"
                        as-child
                        variant="outline"
                        ><Link :href="index()">{{
                            t('All items')
                        }}</Link></Button
                    >
                </SurfaceCard>
                <CursorPagination
                    :previous-cursor="previousCursor"
                    :next-cursor="nextCursor"
                    :page-link="pageLink"
                    :label="t('Catalogue pages')"
                    :disabled="purchasing || loading"
                    @start="loading = true"
                    @finish="loading = false"
                />
            </section>

            <aside
                v-if="!compact && selectedOffer"
                class="shop-detail"
                :aria-label="t('Selected item')"
            >
                <SurfaceCard :title="t('Selected item')">
                    <ShopPurchasePanel
                        :offer="selectedOffer"
                        :processing="purchasing"
                        :loading="loading"
                        :purchased="
                            purchaseForm.recentlySuccessful &&
                            purchasedId === selectedOffer.id
                        "
                        :error="purchaseError"
                        @buy="buy"
                        @refresh="refresh"
                    />
                </SurfaceCard>
            </aside>
        </div>

        <Dialog
            v-if="compact && selectedOffer"
            :open="detailsOpen"
            @update:open="toggleDetails"
        >
            <DialogContent
                class="shop-dialog"
                @close-auto-focus="restoreFocus"
                :show-close-button="!purchasing"
                @escape-key-down="purchasing && $event.preventDefault()"
                @interact-outside="purchasing && $event.preventDefault()"
            >
                <DialogHeader
                    ><DialogTitle>{{ t('Selected item') }}</DialogTitle
                    ><DialogDescription class="sr-only">{{
                        selectedOffer.name
                    }}</DialogDescription></DialogHeader
                >
                <ShopPurchasePanel
                    :offer="selectedOffer"
                    :processing="purchasing"
                    :loading="loading"
                    :purchased="
                        purchaseForm.recentlySuccessful &&
                        purchasedId === selectedOffer.id
                    "
                    :error="purchaseError"
                    @buy="buy"
                    @refresh="refresh"
                />
            </DialogContent>
        </Dialog>
    </div>
</template>
