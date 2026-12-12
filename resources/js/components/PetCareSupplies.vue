<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Package, ShoppingBag } from '@lucide/vue';
import { useId } from 'vue';
import CareItemPicker from '@/components/CareItemPicker.vue';
import ItemBonuses from '@/components/ItemBonuses.vue';
import { Button } from '@/components/ui/button';
import type { CareItemLoadStates } from '@/composables/useCareItems';
import { useI18n } from '@/composables/useI18n';
import { careCategoryLabel } from '@/lib/petCarePresentation';
import { index as shop } from '@/routes/shop';
import type {
    CareCategory,
    CareItem,
    CareItemSelection,
    CareOption,
} from '@/types/pet-care';

defineProps<{
    option: CareOption;
    selectedItems: CareItem[];
    itemsFor: (category: CareCategory) => CareItem[];
    cursors: Partial<Record<CareCategory, string | null>>;
    states: CareItemLoadStates;
    processing: boolean;
    showSupplyHelp: boolean;
}>();
const selection = defineModel<CareItemSelection>({ required: true });
const emit = defineEmits<{ loadCategory: [category: CareCategory] }>();
const { t } = useI18n();
const id = useId();
</script>

<template>
    <section
        v-if="option.requirements.length || option.optional.length"
        class="pet-care-supplies"
        :aria-label="t('Supplies')"
    >
        <div
            v-for="category in [...option.requirements, ...option.optional]"
            :key="category"
            class="pet-care-item-field"
        >
            <div class="pet-care-item-heading">
                <label
                    :id="id + '-label-' + category"
                    :for="
                        itemsFor(category).length
                            ? id + '-' + category
                            : undefined
                    "
                    ><Package :size="15" aria-hidden="true" />{{
                        careCategoryLabel(category, t)
                    }}</label
                >
                <span>{{
                    t('Uses per action: {count}', {
                        count: option.uses[category] ?? 1,
                    })
                }}</span>
            </div>
            <CareItemPicker
                v-if="itemsFor(category).length"
                :id="id + '-' + category"
                v-model="selection[category]"
                :category="category"
                :items="itemsFor(category)"
                :optional="option.optional.includes(category)"
                :disabled="processing"
            />
            <p v-else-if="!states[category]" class="pet-care-missing">
                {{ t('No suitable item in your inventory.') }}
            </p>
            <p
                v-if="states[category] === 'loading'"
                class="dashboard-loading"
                role="status"
            >
                {{ t('Loading...') }}
            </p>
            <div v-else-if="states[category] === 'failed'">
                <p role="alert">
                    <span class="sr-only"
                        >{{ careCategoryLabel(category, t) }}
                    </span>
                    {{ t('Could not load data. Please retry.') }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :aria-describedby="id + '-label-' + category"
                    :disabled="processing"
                    @click="emit('loadCategory', category)"
                    >{{ t('Retry') }}</Button
                >
            </div>
            <Button
                v-if="cursors[category] && states[category] !== 'failed'"
                type="button"
                variant="outline"
                size="sm"
                :disabled="states[category] === 'loading' || processing"
                @click="emit('loadCategory', category)"
                >{{ t('Load more') }}</Button
            >
        </div>
        <ItemBonuses
            v-for="item in selectedItems"
            :key="item.id"
            :bonuses="item.bonuses"
            :effects="[]"
        />
        <div v-if="showSupplyHelp" class="pet-care-supply-help">
            <p>
                {{ t('Choose another option or get supplies.') }}
            </p>
            <Button as-child variant="outline" size="sm"
                ><Link :href="shop()"
                    ><ShoppingBag :size="15" aria-hidden="true" />{{
                        t('Go to shop')
                    }}</Link
                ></Button
            >
        </div>
    </section>
</template>
