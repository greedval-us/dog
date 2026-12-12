<script setup lang="ts">
import QuestHintSlot from '@/components/QuestHintSlot.vue';
import { Head, router } from '@inertiajs/vue3';
import { Coins, Heart, LockKeyhole } from '@lucide/vue';
import { computed, ref } from 'vue';
import ActionHint from '@/components/ActionHint.vue';
import BreedingDogSelection from '@/components/BreedingDogSelection.vue';
import BreedingMatingDialog from '@/components/BreedingMatingDialog.vue';
import BreedingNavigation from '@/components/BreedingNavigation.vue';
import BreedingOwnListings from '@/components/BreedingOwnListings.vue';
import BreedingPartnerOffers from '@/components/BreedingPartnerOffers.vue';
import BreedingPreview from '@/components/BreedingPreview.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import HelpHint from '@/components/HelpHint.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useBreedingListingForms } from '@/composables/useBreedingListingForms';
import { useBreedingMating } from '@/composables/useBreedingMating';
import { useDeadlineRefresh } from '@/composables/useDeadlineRefresh';
import { useI18n } from '@/composables/useI18n';
import { index } from '@/routes/breeding';
import type {
    BreedingForecast,
    BreedingOffer,
    BreedingOfferKind,
    BreedingOfferPagination,
    BreedingOwnListing,
    BreedingParent,
    BreedingPlayerOffer,
    BreedingRules,
    BreedingSelection,
} from '@/types/breeding';
import type { ListingPriceWithDefault } from '@/types/pet-market';

const props = defineProps<{
    serverNow: string;
    cooldownSeconds: number;
    pregnancySeconds: number;
    puppyDecisionDays: number;
    breedingMinimumMonths: number;
    breedingMaximumMonths: number;
    breedingRules: BreedingRules;
    access: { level: number; requiredLevel: number; allowed: boolean };
    dogs: BreedingParent[];
    ownListings: BreedingOwnListing[];
    listingPrice: ListingPriceWithDefault;
    listings: BreedingPlayerOffer[];
    partners: BreedingOffer[];
    selection: BreedingSelection;
    preview: BreedingForecast | null;
    operationToken: string;
    selectedPrice?: number;
    ownPair?: boolean;
    listingPagination?: BreedingOfferPagination;
}>();
const { t, number } = useI18n();
const moving = ref(false);
const selectedDog = computed(() =>
    props.dogs.find((dog) => dog.id === props.selection.petId),
);
const partner = computed(() =>
    (props.selection.kind === 'listing' ? props.listings : props.partners).find(
        (offer) => offer.id === props.selection.partnerId,
    ),
);

const {
    confirmOpen,
    breedingTiming,
    ownPair,
    chargedPrice,
    actionReason,
    errors: matingErrors,
    processing: matingProcessing,
    mate,
} = useBreedingMating(
    props,
    () => selectedDog.value,
    () => partner.value?.price ?? 0,
    () => pending.value,
);
const {
    price: offeredPrice,
    priceError,
    publishing,
    processing: listingProcessing,
    listingErrors,
    removalErrors,
    publish,
    withdraw,
} = useBreedingListingForms(
    props,
    () => selectedDog.value,
    () => pending.value,
);
const pending = computed(
    (): boolean =>
        moving.value || matingProcessing.value || listingProcessing.value,
);
const errors = computed(() =>
    [...matingErrors.value, ...removalErrors.value].filter(
        (error): error is string => typeof error === 'string',
    ),
);

const { now } = useDeadlineRefresh(
    () => props.serverNow,
    () =>
        [
            ...props.dogs,
            ...props.listings.map((offer) => offer.pet),
            ...props.partners.map((offer) => offer.pet),
        ].flatMap((dog) => (dog.cooldownUntil ? [dog.cooldownUntil] : [])),
    [
        'access',
        'puppyDecisionDays',
        'breedingRules',
        'dogs',
        'ownListings',
        'listingPrice',
        'listings',
        'listingPagination',
        'partners',
        'selection',
        'ownPair',
        'selectedPrice',
        'preview',
        'operationToken',
        'serverNow',
    ],
    () => pending.value,
);

function select(
    pet: number,
    kind: BreedingOfferKind | null = null,
    partnerId: number | null = null,
) {
    if (pending.value) return;
    moving.value = true;
    router.get(
        index({ query: { pet, kind, partner: partnerId } }),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                moving.value = false;
            },
        },
    );
}
function selectPartner(kind: BreedingOfferKind, id: number) {
    if (selectedDog.value) select(selectedDog.value.id, kind, id);
}
function listingPageLink(cursor: string): string {
    return index.url({
        query: {
            pet: props.selection.petId,
            kind: props.selection.kind,
            partner: props.selection.partnerId,
            cursor,
        },
    });
}
</script>

<template>
    <div class="breeding-page">
        <Head :title="t('Breeding')" />
        <div class="page-heading-with-help">
            <Heading :title="t('Breeding')" />
            <HelpHint
                :label="t('Breeding')"
                :text="
                    t(
                        'Choose a partner, compare the forecast and begin a new generation.',
                    )
                "
            />
        </div>
        <BreedingNavigation active="breeding" />
        <EmptyState
            v-if="!access.allowed"
            :title="
                access.level >= access.requiredLevel
                    ? t('Breeding is unavailable right now.')
                    : t('Breeding opens at level {level}', {
                          level: number(access.requiredLevel),
                      })
            "
            :description="
                access.level >= access.requiredLevel
                    ? t('breeding.errors.blocked')
                    : t(
                          'Your current level is {level}. Care for your dogs to gain experience.',
                          { level: number(access.level) },
                      )
            "
            :kicker="null"
            ><template #icon><LockKeyhole aria-hidden="true" /></template
        ></EmptyState>
        <template v-else>
            <QuestHintSlot anchors="quest-breeding" />
            <BreedingDogSelection
                id="quest-breeding"
                :dogs="dogs"
                :selected-pet-id="selection.petId"
                :selected-dog="selectedDog"
                :minimum-months="breedingMinimumMonths"
                :maximum-months="breedingMaximumMonths"
                :now="now"
                :disabled="pending"
                @select="select"
            />
            <div
                v-if="errors.length"
                class="breeding-errors"
                role="alert"
                tabindex="-1"
            >
                <InputError
                    v-for="error in errors"
                    :key="error"
                    :message="error"
                />
            </div>
            <BreedingPartnerOffers
                v-if="selectedDog"
                :listings="listings"
                :partners="partners"
                :selection="selection"
                :pagination="listingPagination"
                :page-link="listingPageLink"
                :disabled="pending"
                @select="selectPartner"
                @start="moving = true"
                @finish="moving = false"
            />
            <div v-if="moving" class="dashboard-loading" role="status">
                <Spinner />
                {{ t('Loading puppy forecast...') }}
            </div>
            <BreedingPreview
                v-if="preview"
                :forecast="preview"
                :rules="breedingRules"
            >
                <ActionHint :message="actionReason" />
                <p v-if="ownPair" class="field-hint">
                    {{
                        t(
                            'Both parents belong to you. No breeding fee is charged.',
                        )
                    }}
                </p>
                <div class="breeding-confirm">
                    <div class="breeding-summary-stat">
                        <Coins :size="18" aria-hidden="true" />
                        <strong>{{
                            t('{amount} coins', {
                                amount: number(chargedPrice),
                            })
                        }}</strong>
                        <HelpHint
                            :label="t('Confirm breeding')"
                            :text="breedingTiming"
                        />
                    </div>
                    <Button
                        :disabled="pending || Boolean(actionReason)"
                        @click="confirmOpen = true"
                        ><Heart :size="17" aria-hidden="true" />{{
                            t('Begin breeding')
                        }}</Button
                    >
                </div>
            </BreedingPreview>
            <BreedingOwnListings
                v-if="selectedDog"
                v-model:price="offeredPrice"
                :listing-price="listingPrice"
                :dogs="dogs"
                :selected-dog="selectedDog"
                :listings="ownListings"
                :disabled="pending"
                :publishing="publishing"
                :price-error="priceError"
                :errors="listingErrors"
                @publish="publish"
                @withdraw="withdraw"
            />
        </template>
        <BreedingMatingDialog
            v-model:open="confirmOpen"
            :timing="breedingTiming"
            :puppy-decision-days="puppyDecisionDays"
            :price="chargedPrice"
            :action-reason="actionReason"
            :processing="matingProcessing"
            :errors="matingErrors"
            @confirm="mate"
        />
    </div>
</template>
