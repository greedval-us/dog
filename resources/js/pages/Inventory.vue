<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    LoaderCircle,
    Package,
    ShoppingBag,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import CategoryTabs from '@/components/CategoryTabs.vue';
import CursorPagination from '@/components/CursorPagination.vue';
import Heading from '@/components/Heading.vue';
import HelpHint from '@/components/HelpHint.vue';
import InventoryItemCard from '@/components/InventoryItemCard.vue';
import EmptyState from '@/components/EmptyState.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { index } from '@/routes/inventory';
import { show as playerCard } from '@/routes/players';
import { index as shop } from '@/routes/shop';
import type { InventoryItem } from '@/types/inventory';
import type { ShopCategory } from '@/types/shop';

const props = defineProps<{
    categories: ShopCategory[];
    items: InventoryItem[];
    selectedCategory: number | null;
    inventoryCount: number;
    itemTypesCount: number;
    nextCursor: string | null;
    previousCursor: string | null;
}>();
const { t, number } = useI18n();
const page = usePage();
const loading = ref(false);
const categoryName = computed(
    () =>
        props.categories.find(
            (category) => category.id === props.selectedCategory,
        )?.name ?? t('All my items'),
);
const categoryLink = (category: number | null) =>
    index.url({ query: { category } });
const pageLink = (cursor: string) =>
    index.url({ query: { category: props.selectedCategory, cursor } });
</script>

<template>
    <div class="inventory-page">
        <Head :title="t('Inventory')" />
        <Link
            class="inventory-back"
            :href="playerCard(page.props.auth.user.username)"
            ><ArrowLeft :size="16" aria-hidden="true" />{{
                t('Player card')
            }}</Link
        >
        <div class="shop-heading">
            <div class="page-heading-with-help">
                <Heading :title="t('Inventory')" />
                <HelpHint
                    :text="
                        t('Everything you have collected for your friend.') +
                        ' ' +
                        t(
                            'Care items can be used in Quick actions on your dog’s page.',
                        )
                    "
                />
            </div>
            <Button as-child variant="secondary"
                ><Link :href="shop()"
                    ><ShoppingBag :size="18" aria-hidden="true" />{{
                        t('Visit the shop')
                    }}<ArrowRight :size="17" aria-hidden="true" /></Link
            ></Button>
        </div>

        <div class="inventory-overview inventory-overview--compact">
            <span class="inventory-overview-icon"
                ><Package :size="32" :stroke-width="1.5" aria-hidden="true"
            /></span>
            <dl class="inventory-totals">
                <div>
                    <dt>{{ t('Items') }}</dt>
                    <dd>{{ number(inventoryCount) }}</dd>
                </div>
                <div>
                    <dt>{{ t('Item types') }}</dt>
                    <dd>{{ number(itemTypesCount) }}</dd>
                </div>
            </dl>
        </div>

        <CategoryTabs
            v-if="categories.length"
            :categories="categories"
            :selected-category="selectedCategory"
            :category-link="categoryLink"
            :label="t('Inventory categories')"
            :all-label="t('All my items')"
            :disabled="loading"
            @start="loading = true"
            @finish="loading = false"
        />

        <section
            class="inventory-collection"
            :class="{ 'is-loading': loading }"
            :aria-label="categoryName"
            :aria-busy="loading"
        >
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
                                  count: number(items.length),
                              })
                    }}</span
                >
            </div>
            <TransitionGroup
                v-if="items.length"
                name="catalogue-card"
                tag="div"
                class="inventory-grid"
                appear
            >
                <InventoryItemCard
                    v-for="item in items"
                    :key="item.id"
                    :item="item"
                />
            </TransitionGroup>
            <EmptyState
                v-else
                class="inventory-empty"
                :kicker="null"
                :title="
                    inventoryCount === 0
                        ? t('Your inventory is waiting for its first item')
                        : t('No items on this page')
                "
                :description="
                    inventoryCount === 0
                        ? t(
                              'Choose a treat, a toy or something useful in the shop. Your purchases will appear here.',
                          )
                        : t('Return to all items to see your collection.')
                "
            >
                <template #icon><Package :stroke-width="1.25" /></template>
                <Button as-child
                    ><Link :href="inventoryCount === 0 ? shop() : index()"
                        >{{
                            inventoryCount === 0
                                ? t('Choose something for your dog')
                                : t('All my items')
                        }}<ArrowRight :size="17" aria-hidden="true" /></Link
                ></Button>
            </EmptyState>
            <CursorPagination
                :previous-cursor="previousCursor"
                :next-cursor="nextCursor"
                :page-link="pageLink"
                :label="t('Inventory pages')"
                :disabled="loading"
                @start="loading = true"
                @finish="loading = false"
            />
        </section>
    </div>
</template>
