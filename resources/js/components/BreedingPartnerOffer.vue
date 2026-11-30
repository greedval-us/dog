<script setup lang="ts">
import { Check, Coins, Eye } from '@lucide/vue';
import ActionHint from '@/components/ActionHint.vue';
import BreedingParentCard from '@/components/BreedingParentCard.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useBreedingMessages } from '@/composables/useBreedingMessages';
import { useI18n } from '@/composables/useI18n';
import type { BreedingOffer } from '@/types/breeding';

defineProps<{
    offer: BreedingOffer;
    ownerUsername?: string;
    selected: boolean;
    disabled: boolean;
}>();
const emit = defineEmits<{ select: [] }>();
const { t, number } = useI18n();
const { reason } = useBreedingMessages();
</script>

<template>
    <SurfaceCard class="breeding-offer" :class="{ 'is-selected': selected }">
        <BreedingParentCard :pet="offer.pet" compact />
        <p v-if="ownerUsername !== undefined" class="field-hint">
            {{ t('Owner: {username}', { username: ownerUsername }) }}
        </p>
        <div class="breeding-offer-footer">
            <span
                ><Coins :size="17" aria-hidden="true" />{{
                    t('{amount} coins', { amount: number(offer.price) })
                }}</span
            ><Button
                variant="secondary"
                :aria-pressed="selected"
                :disabled="disabled"
                @click="emit('select')"
                ><Check v-if="selected" :size="16" aria-hidden="true" /><Eye
                    v-else
                    :size="16"
                    aria-hidden="true"
                />{{
                    t(selected ? 'Selected partner' : 'View forecast')
                }}</Button
            >
        </div>
        <ActionHint
            v-if="ownerUsername !== undefined"
            :message="reason(offer.pet.reason)"
        />
    </SurfaceCard>
</template>
