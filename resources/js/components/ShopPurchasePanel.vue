<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Check, Coins, Package, ShoppingBag } from '@lucide/vue';
import { computed, nextTick, useId, useTemplateRef, watch } from 'vue';
import ActionHint from '@/components/ActionHint.vue';
import InputError from '@/components/InputError.vue';
import ItemCharacteristics from '@/components/ItemCharacteristics.vue';
import ItemArtwork from '@/components/ItemArtwork.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { useGameEventTime } from '@/composables/useGameEventTime';
import { shopPurchaseRestriction } from '@/lib/purchaseAvailability';
import { show as player } from '@/routes/players';
import type { ShopOffer } from '@/types/shop';

const props = withDefaults(
    defineProps<{
        offer: ShopOffer;
        processing: boolean;
        loading?: boolean;
        purchased: boolean;
        error: string;
    }>(),
    { loading: false },
);
const emit = defineEmits<{ buy: []; refresh: [] }>();
const { t, number } = useI18n();
const { date, timezone } = useGameEventTime();
const page = usePage();
const id = useId();
const restriction = computed(() =>
    shopPurchaseRestriction(props.offer, Number(page.props.auth.user.coins)),
);
const actionReason = computed(() => {
    switch (restriction.value?.reason) {
        case 'stock':
            return t('This item is out of stock. Choose another item.');
        case 'limit':
            return t('You have reached the purchase limit for this delivery.');
        case 'funds':
            return t('You need {amount} more coins.', {
                amount: number(restriction.value.shortfall),
            });
        default:
            return null;
    }
});
const restockDate = computed(() =>
    props.offer.nextRestockAt ? date(props.offer.nextRestockAt) : null,
);
const errorSummary = useTemplateRef<HTMLDivElement>('errorSummary');
watch(
    () => props.error,
    async (message) => {
        if (message) {
            await nextTick();
            errorSummary.value?.focus();
        }
    },
);
</script>

<template>
    <form
        class="shop-purchase-panel"
        :aria-busy="processing || loading"
        @submit.prevent="!loading && emit('buy')"
    >
        <ItemArtwork :src="offer.imageUrl" :category="offer.categoryCode" />
        <div class="shop-product-heading">
            <span class="section-kicker">{{ offer.category }}</span>
            <h3>{{ offer.name }}</h3>
            <p>{{ offer.description }}</p>
        </div>
        <p class="shop-owned">
            <Package :size="17" aria-hidden="true" />{{
                t('In your inventory: {count}', { count: number(offer.owned) })
            }}
        </p>
        <div class="shop-checkout">
            <div class="shop-price-row">
                <span>{{ t('Price per item') }}</span>
                <strong
                    ><Coins class="coin-icon" :size="23" aria-hidden="true" />{{
                        t('{amount} coins', { amount: number(offer.price) })
                    }}</strong
                >
            </div>
            <Button
                type="submit"
                class="shop-buy-button"
                :disabled="processing || loading || Boolean(actionReason)"
                :aria-busy="processing"
                :aria-describedby="
                    actionReason ? id + '-purchase-reason' : undefined
                "
            >
                <ShoppingBag :size="18" aria-hidden="true" />{{
                    processing ? t('Purchasing…') : t('Buy item')
                }}
            </Button>
            <ActionHint :id="id + '-purchase-reason'" :message="actionReason">
                <Link
                    v-if="restriction?.reason === 'funds'"
                    :href="player(page.props.auth.user.username)"
                    class="text-link"
                    >{{ t('Earn coins at daily work') }}</Link
                >
            </ActionHint>
            <p v-if="purchased" class="shop-success" role="status">
                <Check :size="17" aria-hidden="true" />{{
                    t('Added to your inventory')
                }}
            </p>
            <div
                v-if="error"
                ref="errorSummary"
                tabindex="-1"
                class="shop-errors"
            >
                <InputError :message="error" />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="processing || loading"
                    @click="emit('refresh')"
                    >{{ t('Refresh shop') }}</Button
                >
            </div>
            <p class="shop-purchase-note">
                {{
                    t(
                        offer.competition
                            ? 'Select competition equipment when preparing your event entry.'
                            : 'Care items can be used in Quick actions on your dog’s page.',
                    )
                }}
            </p>
        </div>
        <ItemCharacteristics
            :characteristics="offer.characteristics"
            :bonuses="offer.bonuses"
            :granted-effects="offer.grantedEffects"
            :risks="offer.risks"
            :competition="offer.competition"
        >
            <div v-if="!offer.competition">
                <dt>{{ t('Quality') }}</dt>
                <dd>{{ number(offer.quality) }} / 10</dd>
            </div>
            <div>
                <dt>{{ t('Uses per item') }}</dt>
                <dd>{{ number(offer.usageLimit) }}</dd>
            </div>
            <div v-if="offer.stock !== null">
                <dt>{{ t('In stock') }}</dt>
                <dd>{{ number(offer.stock) }}</dd>
            </div>
            <div v-if="restockDate">
                <dt>{{ t('Next delivery') }}</dt>
                <dd>
                    {{
                        t('{date} {timezone}', { date: restockDate, timezone })
                    }}
                </dd>
            </div>
            <div v-if="offer.purchaseLimit != null">
                <dt>{{ t('Purchase limit per delivery') }}</dt>
                <dd>
                    {{
                        t('{used} / {limit}', {
                            used: number(offer.purchasedThisPeriod ?? 0),
                            limit: number(offer.purchaseLimit),
                        })
                    }}
                </dd>
            </div>
        </ItemCharacteristics>
    </form>
</template>
