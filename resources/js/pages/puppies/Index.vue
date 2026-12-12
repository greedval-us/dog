<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Clock, House, PawPrint, RefreshCw, Tag, X } from '@lucide/vue';
import { computed, ref, shallowRef } from 'vue';
import ActionHint from '@/components/ActionHint.vue';
import BreedingNavigation from '@/components/BreedingNavigation.vue';
import EmptyState from '@/components/EmptyState.vue';
import FormField from '@/components/FormField.vue';
import Heading from '@/components/Heading.vue';
import HelpHint from '@/components/HelpHint.vue';
import InputError from '@/components/InputError.vue';
import PuppyCard from '@/components/PuppyCard.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import CursorPagination from '@/components/CursorPagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useI18n } from '@/composables/useI18n';
import { useBreedingMessages } from '@/composables/useBreedingMessages';
import { useDeadlineRefresh } from '@/composables/useDeadlineRefresh';
import { careDuration } from '@/lib/petCarePresentation';
import { dashboard } from '@/routes';
import { index, keep, surrender } from '@/routes/puppies';
import { store as list, destroy } from '@/routes/puppies/listing';
import type {
    Puppy,
    PuppyPagination,
    PuppyParentTitles,
} from '@/types/breeding';
import type { ListingPriceWithDefault } from '@/types/pet-market';

const props = defineProps<{
    serverNow: string;
    puppyDecisionDays: number;
    puppies: Puppy[];
    parentTitles: PuppyParentTitles;
    listingPrice: ListingPriceWithDefault;
    pregnancies: {
        id: number;
        fatherName: string;
        motherName: string;
        dueAt: string;
    }[];
    freeSlots: number;
    blocked: boolean;
    pagination: PuppyPagination;
    parentId: number | null;
}>();
const { t, number } = useI18n();
const { puppyDecision } = useBreedingMessages();
const decision = computed(() => puppyDecision(props.puppyDecisionDays));
const selectedId = shallowRef<number | null>(null);
const selected = computed(() =>
    props.puppies.find((puppy) => puppy.id === selectedId.value),
);
const action = ref<'keep' | 'list' | 'surrender' | null>(null);
const moving = ref(false);
const keepForm = useForm({ name: '', operation_token: '' });
const listForm = useForm({ price: props.listingPrice.default });
const transferForm = useForm({});
const withdrawForm = useForm({});
const pending = computed(
    () =>
        moving.value ||
        keepForm.processing ||
        listForm.processing ||
        transferForm.processing ||
        withdrawForm.processing,
);
const { now } = useDeadlineRefresh(
    () => props.serverNow,
    () => [
        ...props.pregnancies.map((litter) => litter.dueAt),
        ...props.puppies.map((puppy) => puppy.expiresAt),
    ],
    [
        'puppies',
        'parentTitles',
        'listingPrice',
        'puppyDecisionDays',
        'pregnancies',
        'freeSlots',
        'blocked',
        'pagination',
        'serverNow',
    ],
    () => pending.value,
);
function arrivalLabel(dueAt: string): string {
    const seconds = Math.max(
        0,
        Math.ceil((Date.parse(dueAt) - now.value) / 1000),
    );
    return seconds
        ? t('Puppies arrive in {duration}', {
              duration: careDuration(seconds, t),
          })
        : t('Puppies are arriving...');
}
const errors = computed(() =>
    [
        ...Object.values(keepForm.errors),
        ...Object.values(listForm.errors),
        ...Object.values(transferForm.errors),
    ].filter((error): error is string => typeof error === 'string'),
);
const withdrawErrors = computed(() =>
    Object.values(withdrawForm.errors).filter(
        (error): error is string => typeof error === 'string',
    ),
);
const title = computed(() =>
    t(
        action.value === 'keep'
            ? 'Take your puppy home'
            : action.value === 'list'
              ? 'Offer a puppy for sale'
              : 'Send puppy to the kennel',
    ),
);
const pageLink = (cursor: string) =>
    index.url({ query: { parent: props.parentId, cursor } });
function open(puppy: Puppy, nextAction: 'keep' | 'list' | 'surrender') {
    if (pending.value || props.blocked) return;
    selectedId.value = puppy.id;
    action.value = nextAction;
    keepForm.clearErrors();
    listForm.clearErrors();
    transferForm.clearErrors();
    keepForm.name = puppy.name;
    keepForm.operation_token = crypto.randomUUID();
    listForm.price = puppy.price ?? props.listingPrice.default;
}
function submit() {
    if (!selected.value || pending.value || props.blocked) return;
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            action.value = null;
        },
    };
    if (action.value === 'keep' && props.freeSlots > 0)
        keepForm.submit(keep(selected.value.id), options);
    else if (action.value === 'list')
        listForm.submit(list(selected.value.id), options);
    else if (action.value === 'surrender')
        transferForm.submit(surrender(selected.value.id), options);
}
</script>

<template>
    <div class="breeding-page">
        <Head :title="t('My puppies')" />
        <div class="breeding-heading">
            <div class="page-heading-with-help">
                <Heading :title="t('My puppies')" />
                <HelpHint
                    :label="t('My puppies')"
                    :text="
                        t(
                            'Keep a new friend, find a buyer or let the kennel find a home.',
                        )
                    "
                />
            </div>
            <Button
                variant="secondary"
                :disabled="pending"
                @click="router.reload()"
                ><RefreshCw :size="16" aria-hidden="true" />{{
                    t('Refresh')
                }}</Button
            >
        </div>
        <BreedingNavigation active="puppies" />
        <div class="breeding-summary">
            <span class="breeding-summary-stat">
                <PawPrint :size="18" aria-hidden="true" />
                <strong>{{
                    t('Free places: {count}', { count: number(freeSlots) })
                }}</strong>
                <HelpHint
                    :label="t('Manage dog places')"
                    :text="
                        t(
                            'Puppies keep their birth date while waiting. One real day equals one game month. Taking one home uses a free dog slot.',
                        )
                    "
                />
            </span>
            <span class="breeding-summary-stat">
                <Clock :size="18" aria-hidden="true" />
                <span>{{ decision.label }}</span>
                <HelpHint
                    :label="decision.label"
                    :text="decision.description"
                />
            </span>
        </div>
        <ActionHint :message="blocked ? t('breeding.errors.blocked') : null" />
        <p v-if="parentId" class="field-hint">
            {{ t('Showing puppies of the selected parent.') }}
            <Link :href="index()" class="text-link">{{
                t('Show all puppies')
            }}</Link>
        </p>
        <SurfaceCard
            v-if="pregnancies.length"
            :title="t('Expected litters')"
            class="breeding-intro"
            ><div
                v-for="litter in pregnancies"
                :key="litter.id"
                class="breeding-pregnancy"
            >
                <Clock :size="20" aria-hidden="true" />
                <div>
                    <strong
                        >{{ litter.motherName }} ×
                        {{ litter.fatherName }}</strong
                    >
                    <p>{{ arrivalLabel(litter.dueAt) }}</p>
                </div>
            </div></SurfaceCard
        >
        <InputError
            v-for="error in withdrawErrors"
            :key="error"
            :message="error"
            role="alert"
        />
        <div v-if="puppies.length" class="puppy-grid">
            <PuppyCard
                v-for="puppy in puppies"
                :key="puppy.id"
                :puppy="puppy"
                :parent-titles="parentTitles"
            >
                <p v-if="puppy.status === 'listed'" class="puppy-sale-status">
                    {{
                        t('For sale: {amount} coins', {
                            amount: number(puppy.price ?? 0),
                        })
                    }}
                </p>
                <ActionHint
                    v-if="freeSlots < 1"
                    :message="t('A free dog slot is needed to keep a puppy.')"
                    ><Link :href="dashboard()" class="text-link">{{
                        t('Manage dog places')
                    }}</Link></ActionHint
                >
                <div class="puppy-actions">
                    <Button
                        :disabled="pending || blocked || freeSlots < 1"
                        @click="open(puppy, 'keep')"
                        ><PawPrint :size="16" aria-hidden="true" />{{
                            t('Keep puppy')
                        }}</Button
                    ><Button
                        variant="secondary"
                        :disabled="pending || blocked"
                        @click="open(puppy, 'list')"
                        ><Tag :size="16" aria-hidden="true" />{{
                            t(
                                puppy.status === 'listed'
                                    ? 'Change sale price'
                                    : 'Sell puppy',
                            )
                        }}</Button
                    ><Button
                        v-if="puppy.status === 'listed'"
                        variant="secondary"
                        :disabled="pending || blocked"
                        @click="
                            withdrawForm.submit(destroy(puppy.id), {
                                preserveScroll: true,
                            })
                        "
                        ><X :size="16" aria-hidden="true" />{{
                            t('Withdraw from sale')
                        }}</Button
                    ><Button
                        variant="outline"
                        :disabled="pending || blocked"
                        @click="open(puppy, 'surrender')"
                        ><House :size="16" aria-hidden="true" />{{
                            t('Send to kennel')
                        }}</Button
                    >
                </div>
            </PuppyCard>
        </div>
        <EmptyState
            v-else
            :title="t('Your new generation is still ahead')"
            :description="
                t(
                    'Puppies assigned to you will appear here after a litter is born.',
                )
            "
            :kicker="null"
        />
        <CursorPagination
            :previous-cursor="pagination.previousCursor"
            :next-cursor="pagination.nextCursor"
            :page-link="pageLink"
            :label="t('Puppy pages')"
            :disabled="pending"
            @start="moving = true"
            @finish="moving = false"
        />
        <Dialog
            :open="action !== null && Boolean(selected)"
            @update:open="!pending && !$event && (action = null)"
            ><DialogContent
                ><DialogHeader
                    ><DialogTitle>{{ title }}</DialogTitle
                    ><DialogDescription
                        >{{ selected?.name }} · {{ selected?.breed }} ·
                        {{ selected?.coatLabel }}</DialogDescription
                    ></DialogHeader
                >
                <form class="form-stack" @submit.prevent="submit">
                    <FormField
                        v-if="action === 'keep'"
                        id="puppy-keep-name"
                        :label="t('Dog name')"
                        :error="keepForm.errors.name"
                        v-slot="{ field }"
                        ><Input
                            v-bind="field"
                            v-model="keepForm.name"
                            maxlength="64"
                            required
                            :disabled="pending" /></FormField
                    ><FormField
                        v-if="action === 'list'"
                        id="puppy-sale-price"
                        :label="t('Sale price in coins')"
                        :error="listForm.errors.price"
                        v-slot="{ field }"
                        ><Input
                            v-bind="field"
                            v-model="listForm.price"
                            type="number"
                            :min="listingPrice.min"
                            :max="listingPrice.max"
                            step="1"
                            required
                            :disabled="pending"
                    /></FormField>
                    <p v-if="action === 'list'" class="field-hint">
                        {{
                            t(
                                'The sale ends at the decision deadline. If no buyer takes the puppy, it goes to the kennel.',
                            )
                        }}
                    </p>
                    <p v-if="action === 'surrender'">
                        {{
                            t(
                                'The puppy leaves your litter and becomes available at the kennel. This transfer cannot be undone.',
                            )
                        }}
                    </p>
                    <InputError
                        v-for="error in errors"
                        :key="error"
                        :message="error"
                        role="alert"
                    /><DialogFooter
                        ><Button
                            type="button"
                            variant="secondary"
                            :disabled="pending"
                            @click="action = null"
                            >{{ t('Cancel') }}</Button
                        ><Button
                            type="submit"
                            :disabled="
                                pending ||
                                blocked ||
                                (action === 'keep' && freeSlots < 1)
                            "
                            ><Spinner v-if="pending" /><PawPrint
                                v-else-if="action === 'keep'"
                                :size="16"
                                aria-hidden="true"
                            /><Tag
                                v-else-if="action === 'list'"
                                :size="16"
                                aria-hidden="true"
                            /><House v-else :size="16" aria-hidden="true" />{{
                                pending ? t('Saving...') : t('Confirm')
                            }}</Button
                        ></DialogFooter
                    >
                </form>
            </DialogContent></Dialog
        >
    </div>
</template>
