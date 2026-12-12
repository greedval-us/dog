<script setup lang="ts">
import { Upload, X } from '@lucide/vue';
import FormField from '@/components/FormField.vue';
import InputError from '@/components/InputError.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/composables/useI18n';
import type { BreedingOwnListing, BreedingParent } from '@/types/breeding';
import type { ListingPriceRange } from '@/types/pet-market';

defineProps<{
    dogs: BreedingParent[];
    selectedDog: BreedingParent;
    listings: BreedingOwnListing[];
    listingPrice: ListingPriceRange;
    disabled: boolean;
    publishing: boolean;
    priceError?: string;
    errors: string[];
}>();
const price = defineModel<number | string>('price', { required: true });
const emit = defineEmits<{ publish: []; withdraw: [listingId: number] }>();
const { t, number } = useI18n();
</script>

<template>
    <SurfaceCard :title="t('Your breeding offers')" class="breeding-intro">
        <form
            v-if="selectedDog.sex === 'male'"
            class="breeding-listing-form"
            @submit.prevent="emit('publish')"
        >
            <FormField
                id="breeding-price"
                :label="t('Breeding fee in coins')"
                :error="priceError"
                v-slot="{ field }"
                ><Input
                    v-bind="field"
                    v-model="price"
                    type="number"
                    :min="listingPrice.min"
                    :max="listingPrice.max"
                    step="1"
                    required
                    :disabled="disabled"
            /></FormField>
            <Button
                type="submit"
                :disabled="disabled || Boolean(selectedDog.reason)"
                ><Spinner v-if="publishing" /><Upload
                    v-else
                    :size="16"
                    aria-hidden="true"
                />{{ t('Publish or update offer') }}</Button
            >
        </form>
        <p v-else class="field-hint">
            {{ t('Select a male dog to publish a breeding offer.') }}
        </p>
        <InputError
            v-for="error in errors"
            :key="error"
            :message="error"
            role="alert"
        />
        <div
            v-for="offer in listings.filter((item) => item.isActive)"
            :key="offer.id"
            class="breeding-own-offer"
        >
            <span
                >{{ dogs.find((dog) => dog.id === offer.petId)?.name }}
                ·
                {{ t('{amount} coins', { amount: number(offer.price) }) }}</span
            ><Button
                variant="secondary"
                size="sm"
                :disabled="disabled"
                @click="emit('withdraw', offer.id)"
                ><X :size="16" aria-hidden="true" />{{
                    t('Withdraw offer')
                }}</Button
            >
        </div>
    </SurfaceCard>
</template>
