<script setup lang="ts">
import { ArrowRight, Check, Coins } from '@lucide/vue';
import { computed, useId } from 'vue';
import ItemArtwork from '@/components/ItemArtwork.vue';
import { useI18n } from '@/composables/useI18n';
import { stateLabels } from '@/lib/petLabels';
import type { DogState } from '@/types/pet';
import type { ShopOffer } from '@/types/shop';

const props = defineProps<{
    offer: ShopOffer;
    selected: boolean;
    disabled: boolean;
}>();
const emit = defineEmits<{ select: [button: HTMLButtonElement] }>();
const { t, number } = useI18n();
const id = useId();
const availabilityId = computed(() => {
    if (props.offer.soldOut || props.offer.stock === 0) return id + '-sold-out';
    return props.offer.stock !== null ? id + '-stock' : null;
});
const bonuses = computed(() =>
    Object.entries(props.offer.bonuses).map(([state, value]) => ({
        state,
        text: `${t(stateLabels[state as DogState] ?? state)} +${number(value)} ${t('p.p.')}`,
    })),
);

function select(event: MouseEvent) {
    emit('select', event.currentTarget as HTMLButtonElement);
}
</script>

<template>
    <button
        type="button"
        class="shop-item"
        :class="{ 'is-selected': selected }"
        :aria-pressed="selected"
        :aria-label="t('View {name}', { name: offer.name })"
        :aria-describedby="
            [
                id + '-price',
                availabilityId,
                bonuses.length ? id + '-bonuses' : null,
            ]
                .filter(Boolean)
                .join(' ')
        "
        :disabled="disabled"
        @click="select"
    >
        <span class="shop-item-image">
            <ItemArtwork
                :src="offer.imageUrl"
                :category="offer.categoryCode"
                lazy
            />
            <span
                v-if="offer.soldOut || offer.stock === 0"
                :id="id + '-sold-out'"
                class="shop-stock-badge"
                >{{ t('Sold out') }}</span
            >
            <span v-if="selected" class="shop-item-check"
                ><Check :size="16" aria-hidden="true"
            /></span>
        </span>
        <span class="shop-item-body">
            <span class="shop-item-category">{{ offer.category }}</span>
            <strong class="shop-item-name">{{ offer.name }}</strong>
            <span class="shop-item-uses">
                <span v-if="offer.competition">{{
                    t(`events.slot.${offer.competition.slot}`)
                }}</span>
                <span v-else>{{
                    t('Quality {value}', {
                        value: number(offer.quality) + '/10',
                    })
                }}</span>
                <span>{{
                    t('Uses: {count}', { count: number(offer.usageLimit) })
                }}</span>
            </span>
            <span
                v-if="bonuses.length"
                :id="id + '-bonuses'"
                class="shop-item-uses shop-item-bonuses"
            >
                <span v-for="bonus in bonuses" :key="bonus.state">{{
                    bonus.text
                }}</span>
            </span>
            <span
                v-if="offer.stock !== null || offer.owned > 0"
                class="shop-item-uses"
            >
                <span v-if="offer.stock !== null" :id="id + '-stock'">{{
                    t('In stock: {count}', { count: number(offer.stock) })
                }}</span>
                <span v-if="offer.owned > 0" class="shop-item-owned">{{
                    t('Owned: {count}', { count: number(offer.owned) })
                }}</span>
            </span>
            <span class="shop-item-bottom">
                <strong :id="id + '-price'" class="shop-item-price"
                    ><Coins class="coin-icon" :size="18" aria-hidden="true" />{{
                        t('{amount} coins', { amount: number(offer.price) })
                    }}</strong
                >
                <span class="shop-view"
                    >{{ t('Details')
                    }}<ArrowRight :size="15" aria-hidden="true"
                /></span>
            </span>
        </span>
    </button>
</template>
