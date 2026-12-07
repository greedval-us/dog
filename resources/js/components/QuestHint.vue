<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, BookOpen } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { useQuestActions } from '@/composables/useQuestActions';
import { questDestination } from '@/lib/questHint';
import { index } from '@/routes/onboarding';
import type { QuestHint } from '@/types/onboarding';

const props = defineProps<{ hint: QuestHint; informational?: boolean }>();
const emit = defineEmits<{ dismiss: [] }>();
const page = usePage();
const { t } = useI18n();
const { skipStep, setHints, processing, error } = useQuestActions();
const anotherPage = computed(() => {
    const base = 'http://localhost';
    const current = new URL(page.url, base);
    const destination = new URL(props.hint.url, base);
    return (
        current.pathname !== destination.pathname ||
        (destination.search && destination.search !== current.search)
    );
});
</script>

<template>
    <aside class="quest-hint" :aria-label="t('Quest hint')">
        <div class="quest-hint-copy" aria-live="polite" aria-atomic="true">
            <Link :href="index()" class="quest-hint-chapter">
                <BookOpen :size="16" aria-hidden="true" />
                {{ t('Quest journal') }} · {{ hint.chapterTitle }}
            </Link>
            <h2>{{ hint.title }}</h2>
            <p>{{ hint.hint }}</p>
        </div>
        <div class="quest-actions">
            <Button v-if="informational" size="sm" @click="emit('dismiss')">{{
                t('Got it')
            }}</Button>
            <Button v-else-if="anotherPage" size="sm" as-child>
                <Link :href="questDestination(hint, hint.stepId)">
                    {{ t('Go to step') }}
                    <ArrowRight :size="15" aria-hidden="true" />
                </Link>
            </Button>
            <Button
                v-if="!informational"
                type="button"
                size="sm"
                variant="secondary"
                :disabled="processing"
                @click="skipStep(hint.stepId)"
                >{{ t('Skip step') }}</Button
            >
            <Button
                type="button"
                size="sm"
                variant="ghost"
                :disabled="processing"
                @click="setHints(false)"
                >{{ t('Turn off hints') }}</Button
            >
        </div>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
    </aside>
</template>
