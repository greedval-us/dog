<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { House } from '@lucide/vue';
import { computed } from 'vue';
import ActionHint from '@/components/ActionHint.vue';
import BreedingParentCard from '@/components/BreedingParentCard.vue';
import HelpHint from '@/components/HelpHint.vue';
import OwnedDogSelector from '@/components/OwnedDogSelector.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useBreedingMessages } from '@/composables/useBreedingMessages';
import { useI18n } from '@/composables/useI18n';
import { careDuration } from '@/lib/petCarePresentation';
import { index as kennel } from '@/routes/kennel';
import type { BreedingParent } from '@/types/breeding';

const props = defineProps<{
    dogs: BreedingParent[];
    selectedPetId: number | null;
    selectedDog?: BreedingParent;
    minimumMonths: number;
    maximumMonths: number;
    now: number;
    disabled: boolean;
}>();
const emit = defineEmits<{ select: [petId: number] }>();
const { t, number } = useI18n();
const { reason } = useBreedingMessages();
const cooldownRemaining = computed(() => {
    const deadline = props.selectedDog?.cooldownUntil;
    return deadline ? Math.ceil((Date.parse(deadline) - props.now) / 1000) : 0;
});
</script>

<template>
    <SurfaceCard class="breeding-intro">
        <template #header>
            <div class="page-heading-with-help">
                <h2 class="breeding-section-title">{{ t('Your dog') }}</h2>
                <HelpHint
                    :label="t('Your dog')"
                    :text="
                        t(
                            'Both dogs must be at least {minimum} and under {maximum} game months old, available and free of untreated diseases. Pair unrelated, purebred dogs of opposite sexes from the same breed. One real day equals one game month.',
                            {
                                minimum: number(minimumMonths),
                                maximum: number(maximumMonths),
                            },
                        )
                    "
                />
            </div>
        </template>
        <OwnedDogSelector
            v-if="dogs.length"
            id="breeding-dog"
            :dogs="dogs"
            :selected-pet-id="selectedPetId"
            select-class="breeding-select"
            :disabled="disabled"
            @select="emit('select', $event)"
        />
        <template v-else>
            <p>{{ t('You need a dog to begin breeding.') }}</p>
            <Button as-child variant="secondary"
                ><Link :href="kennel()"
                    ><House :size="16" aria-hidden="true" />{{
                        t('Visit the kennel')
                    }}</Link
                ></Button
            >
        </template>
        <BreedingParentCard v-if="selectedDog" :pet="selectedDog" compact />
        <ActionHint :message="reason(selectedDog?.reason ?? null)" />
        <p v-if="cooldownRemaining > 0" class="field-hint">
            {{
                t('Next breeding in {duration}', {
                    duration: careDuration(cooldownRemaining, t),
                })
            }}
        </p>
    </SurfaceCard>
</template>
