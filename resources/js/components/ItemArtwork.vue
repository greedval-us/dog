<script setup lang="ts">
import {
    Bone,
    CircleDot,
    Dumbbell,
    Footprints,
    Package,
    Ribbon,
    Shirt,
    Sparkles,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    src: string | null;
    category: string;
    lazy?: boolean;
}>();
const failed = ref(false);
watch(
    () => props.src,
    () => {
        failed.value = false;
    },
);
const icons = {
    food: Bone,
    sports: Dumbbell,
    clothing: Shirt,
    collars: Ribbon,
    leashes: Footprints,
    care: Sparkles,
    toys: CircleDot,
    ammunition: Ribbon,
    competition: Ribbon,
};
const icon = computed(
    () => icons[props.category as keyof typeof icons] ?? Package,
);
</script>

<template>
    <span
        class="shop-artwork"
        :class="'shop-artwork--' + category"
        aria-hidden="true"
    >
        <img
            v-if="src && !failed"
            :key="src"
            :src="src"
            alt=""
            width="320"
            height="320"
            :loading="lazy ? 'lazy' : 'eager'"
            decoding="async"
            @error="failed = true"
        />
        <span v-else class="shop-artwork-circle"
            ><component
                :is="icon"
                :size="48"
                :stroke-width="1.25"
                aria-hidden="true"
        /></span>
    </span>
</template>
