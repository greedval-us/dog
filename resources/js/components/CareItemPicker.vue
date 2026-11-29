<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { computed } from 'vue';
import ItemArtwork from '@/components/ItemArtwork.vue';
import { useI18n } from '@/composables/useI18n';
import type { CareCategory, CareItem } from '@/types/pet-care';

const props = defineProps<{
    id: string;
    category: CareCategory;
    items: CareItem[];
    optional: boolean;
    disabled: boolean;
}>();
const model = defineModel<number>();
const selected = computed(() =>
    props.items.find((item) => item.id === model.value),
);
const { t, number } = useI18n();
function details(item: CareItem) {
    return [
        t('{count} uses left', { count: number(item.remainingUses) }),
        t('Quality {value}', { value: number(item.quality) }),
    ].join(' · ');
}
</script>

<template>
    <div class="pet-care-item-picker">
        <ItemArtwork
            class="item-thumbnail"
            :category="category"
            :src="selected?.imageUrl ?? null"
        />
        <span class="pet-care-item-value" aria-hidden="true">
            <strong v-if="selected">{{ selected.name }}</strong>
            <small v-if="selected">{{ details(selected) }}</small>
            <span v-else-if="optional">{{ t('Do not use (optional)') }}</span>
        </span>
        <ChevronDown :size="16" aria-hidden="true" />
        <select :id="id" v-model="model" :disabled="disabled">
            <option v-if="optional" :value="undefined">
                {{ t('Do not use (optional)') }}
            </option>
            <option v-for="item in items" :key="item.id" :value="item.id">
                {{ item.name }} · {{ details(item) }}
            </option>
        </select>
    </div>
</template>
