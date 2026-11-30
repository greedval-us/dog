<script setup lang="ts">
import { House, Users } from '@lucide/vue';
import BreedingPartnerOffer from '@/components/BreedingPartnerOffer.vue';
import CursorPagination from '@/components/CursorPagination.vue';
import HelpHint from '@/components/HelpHint.vue';
import { useI18n } from '@/composables/useI18n';
import type {
    BreedingOffer,
    BreedingOfferKind,
    BreedingOfferPagination,
    BreedingPlayerOffer,
    BreedingSelection,
} from '@/types/breeding';

defineProps<{
    listings: BreedingPlayerOffer[];
    partners: BreedingOffer[];
    selection: BreedingSelection;
    pagination?: BreedingOfferPagination;
    pageLink: (cursor: string) => string;
    disabled: boolean;
}>();
const emit = defineEmits<{
    select: [kind: BreedingOfferKind, id: number];
    start: [];
    finish: [];
}>();
const { t } = useI18n();
</script>

<template>
    <div class="breeding-offer-sections">
        <section class="breeding-section">
            <h2 class="breeding-section-title">
                <Users :size="22" aria-hidden="true" />{{
                    t('Player breeding offers')
                }}
            </h2>
            <div v-if="listings.length" class="breeding-offer-grid">
                <BreedingPartnerOffer
                    v-for="offer in listings"
                    :key="offer.id"
                    :offer="offer"
                    :owner-username="offer.owner.username"
                    :selected="
                        selection.kind === 'listing' &&
                        selection.partnerId === offer.id
                    "
                    :disabled="disabled"
                    @select="emit('select', 'listing', offer.id)"
                />
            </div>
            <p v-else class="field-hint">
                {{
                    t(
                        'No player offers match your dog yet. A kennel partner can help.',
                    )
                }}
            </p>
            <CursorPagination
                :previous-cursor="pagination?.previousCursor ?? null"
                :next-cursor="pagination?.nextCursor ?? null"
                :page-link="pageLink"
                :label="t('Breeding offer pages')"
                :disabled="disabled"
                @start="emit('start')"
                @finish="emit('finish')"
            />
        </section>
        <section class="breeding-section">
            <div class="page-heading-with-help">
                <h2 class="breeding-section-title">
                    <House :size="22" aria-hidden="true" />{{
                        t('Kennel partners')
                    }}
                </h2>
                <HelpHint
                    :label="t('Kennel partners')"
                    :text="
                        t(
                            'Kennel partners have fixed characteristics. The kennel keeps its share of the litter.',
                        )
                    "
                />
            </div>
            <div v-if="partners.length" class="breeding-offer-grid">
                <BreedingPartnerOffer
                    v-for="offer in partners"
                    :key="offer.id"
                    :offer="offer"
                    :selected="
                        selection.kind === 'partner' &&
                        selection.partnerId === offer.id
                    "
                    :disabled="disabled"
                    @select="emit('select', 'partner', offer.id)"
                />
            </div>
            <p v-else class="field-hint">
                {{
                    t(
                        'No kennel partner is currently available for this breed.',
                    )
                }}
            </p>
        </section>
    </div>
</template>
