<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, inject, onBeforeUnmount, shallowRef, watch } from 'vue';
import { questHintTarget } from '@/lib/questHint';

const props = defineProps<{ anchors: string }>();
const target = inject(questHintTarget, null);
const element = shallowRef<HTMLElement | null>(null);
const page = usePage();
const matches = computed(() => {
    const anchor = page.props.onboarding?.hint?.anchor;
    return target && anchor && props.anchors.split(' ').includes(anchor);
});

watch(
    element,
    (next, previous) => {
        if (target && (next || target.value === previous)) target.value = next;
    },
    { flush: 'post' },
);
onBeforeUnmount(() => {
    if (target && target.value === element.value) target.value = null;
});
</script>

<template>
    <div v-if="matches" ref="element" class="quest-hint-slot" />
</template>
