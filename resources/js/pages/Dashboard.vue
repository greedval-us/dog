<script setup lang="ts">
import { Deferred, Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import { petActivityProps } from '@/lib/petActivityProps';
import { ArrowRight } from '@lucide/vue';
import GameAssetArtwork from '@/components/GameAssetArtwork.vue';
import PetAppearanceControls from '@/components/PetAppearanceControls.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import PetCondition from '@/components/PetCondition.vue';
import PetDetails from '@/components/PetDetails.vue';
import PetHero from '@/components/PetHero.vue';
import PetOwnershipActions from '@/components/PetOwnershipActions.vue';
import PetQuickActions from '@/components/PetQuickActions.vue';
import PetSlots from '@/components/PetSlots.vue';
import type { PetSlot } from '@/types/pet-slot';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { image } from '@/routes/assets';
import type { PetAppearance } from '@/types/appearance';
import { index as kennel } from '@/routes/kennel';
import type { PlayerPet } from '@/types/pet';
import type { PetCare } from '@/types/pet-care';
import type { PetSkills } from '@/types/pet-skill';
import type { PetCareer } from '@/types/pet-career';
import type { PetOwnership } from '@/types/pet-market';

const props = defineProps<{
    dashboardSelection: { petId: number | null; url: string };
    dashboardPetId: number | null;
    pet: PlayerPet | null;
    canClaimStarterPet: boolean;
    appearance?: PetAppearance | null;
    slots: PetSlot[];
    care?: PetCare | null;
    skills?: PetSkills | null;
    career?: PetCareer | null;
    ownership?: PetOwnership | null;
}>();
const { t } = useI18n();
const matchesSelection = computed(
    () =>
        props.dashboardPetId === props.dashboardSelection.petId &&
        (props.pet?.id ?? null) === props.dashboardSelection.petId,
);
const selectionChanged = ref(!matchesSelection.value);
const reloadingSelection = ref(false);

function reloadSelection() {
    if (reloadingSelection.value) return;
    router.visit(props.dashboardSelection.url, {
        replace: true,
        preserveScroll: true,
        headers: backgroundRequestHeaders,
        onStart: () => {
            reloadingSelection.value = true;
        },
        onHttpException: () => false,
        onNetworkError: () => false,
        onFinish: () => {
            reloadingSelection.value = false;
        },
    });
}

onMounted(() => {
    if (selectionChanged.value) reloadSelection();
});
watch(
    [matchesSelection, () => props.dashboardSelection],
    ([matches, selection], [, previousSelection]) => {
        if (matches) {
            if (selection !== previousSelection) selectionChanged.value = false;
        } else if (!selectionChanged.value) {
            // Keep mixed partial responses hidden until a complete selection arrives.
            selectionChanged.value = true;
            reloadSelection();
        }
    },
);

usePoll(60_000, {
    only: petActivityProps,
    headers: backgroundRequestHeaders,
});
</script>

<template>
    <div class="my-dog-page">
        <Head :title="t('My dog')" />
        <PetSlots
            v-if="!selectionChanged"
            :key="'slots-' + dashboardSelection.petId"
            :slots="slots"
            :selected-pet-id="pet?.id ?? null"
            :selected-portrait-id="appearance?.portraitId ?? null"
            :can-claim-starter-pet="canClaimStarterPet"
        />
        <div v-if="selectionChanged" role="status">
            <p v-if="reloadingSelection">{{ t('Loading...') }}</p>
            <template v-else>
                <p>{{ t('Could not load data. Please retry.') }}</p>
                <Button @click="reloadSelection">{{ t('Retry') }}</Button>
            </template>
        </div>
        <template v-else-if="!pet">
            <Heading
                :title="t('My dog')"
                :description="t('A place for your future best friend.')"
            />
            <EmptyState
                :title="t('There are currently no dogs in your care.')"
                :description="
                    canClaimStarterPet
                        ? t(
                              'A new friend is waiting at the kennel. Choose a breed and take your dog home for free.',
                          )
                        : t('There are currently no dogs in your care.')
                "
            >
                <Button as-child
                    ><Link :href="kennel()"
                        >{{ t('Visit the kennel') }} <ArrowRight /></Link
                ></Button>
            </EmptyState>
        </template>
        <div v-else :key="pet.id" class="pet-dossier pet-dossier-compact">
            <img
                v-if="appearance?.backgroundId"
                class="pet-profile-scene"
                :src="
                    image.url({
                        asset: appearance.backgroundId,
                        variant: 'image',
                    })
                "
                alt=""
                aria-hidden="true"
                width="1672"
                height="941"
            />
            <div class="pet-stage">
                <PetHero :pet="pet" :care="care ?? null">
                    <template #appearance>
                        <Deferred data="appearance">
                            <template #fallback>
                                <figure class="pet-hero-portrait">
                                    <div
                                        class="dashboard-loading dashboard-skeleton-portrait"
                                        role="status"
                                    >
                                        <span class="sr-only">{{
                                            t('Loading...')
                                        }}</span>
                                    </div>
                                </figure>
                            </template>
                            <template #rescue="{ reloading }">
                                <figure class="pet-hero-portrait">
                                    <GameAssetArtwork
                                        :asset-id="null"
                                        :alt="
                                            t('Illustration of {breed}', {
                                                breed: pet.breed,
                                            })
                                        "
                                    />
                                    <figcaption role="alert">
                                        <p>
                                            {{
                                                t(
                                                    'Could not load data. Please retry.',
                                                )
                                            }}
                                        </p>
                                        <Button
                                            :disabled="reloading"
                                            @click="
                                                router.reload({
                                                    only: ['appearance'],
                                                })
                                            "
                                            >{{ t('Retry') }}</Button
                                        >
                                    </figcaption>
                                </figure>
                            </template>
                            <figure class="pet-hero-portrait">
                                <Transition name="pet-portrait" mode="out-in">
                                    <GameAssetArtwork
                                        :key="
                                            appearance?.portraitId ??
                                            'placeholder'
                                        "
                                        :asset-id="
                                            appearance?.portraitId ?? null
                                        "
                                        :alt="
                                            t('Illustration of {breed}', {
                                                breed: pet.breed,
                                            })
                                        "
                                    />
                                </Transition>
                            </figure>
                            <PetAppearanceControls
                                v-if="
                                    appearance &&
                                    (pet.lifecycle.status === 'active' ||
                                        pet.lifecycle.status === 'retired')
                                "
                                :pet-id="pet.id"
                                :appearance="appearance"
                            />
                        </Deferred>
                    </template>
                </PetHero>
                <aside
                    class="pet-sidebar"
                    :aria-label="t('Wellbeing and care')"
                >
                    <PetCondition :states="pet.states" />
                    <Deferred data="care">
                        <template #fallback>
                            <div
                                class="dashboard-loading dashboard-skeleton-care"
                                role="status"
                            >
                                <span class="sr-only">{{
                                    t('Loading...')
                                }}</span>
                                <span
                                    v-for="item in 5"
                                    :key="item"
                                    aria-hidden="true"
                                />
                            </div>
                        </template>
                        <template #rescue="{ reloading }">
                            <div role="alert">
                                <p>
                                    {{
                                        t('Could not load data. Please retry.')
                                    }}
                                </p>
                                <Button
                                    :disabled="reloading"
                                    @click="
                                        router.reload({
                                            only: petActivityProps,
                                        })
                                    "
                                    >{{ t('Retry') }}</Button
                                >
                            </div>
                        </template>
                        <PetQuickActions
                            v-if="care"
                            :key="pet.id"
                            class="pet-care-dashboard"
                            :pet="pet"
                            :care="care"
                        />
                    </Deferred>
                </aside>
            </div>
            <PetOwnershipActions
                v-if="ownership"
                :key="pet.id"
                :pet="pet"
                :ownership="ownership"
            />
            <PetDetails
                :key="pet.id"
                :pet="pet"
                :care="care ?? null"
                :skills="skills ?? null"
                :career="career"
            />
        </div>
    </div>
</template>
