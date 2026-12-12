<script setup lang="ts">
import {
    Clock3,
    History,
    MessageCircle,
    Sparkles,
    Stethoscope,
} from '@lucide/vue';
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { stateLabels, statLabels } from '@/lib/petLabels';
import type {
    PetHistoryChange,
    PetHistoryEntry,
    PetHistoryUnit,
} from '@/types/pet-history';

defineProps<{ entry: PetHistoryEntry }>();
const { t, number, locale } = useI18n();
const metricFormatter = computed(
    () => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 2 }),
);
const metricLabels: Record<string, string> = {
    ...stateLabels,
    ...statLabels,
    coins: 'Coins',
    gems: 'Gems',
    level: 'Skill level',
    skill_level: 'Skill level',
};

function metricLabel(change: PetHistoryChange): string {
    return change.label ?? t(metricLabels[change.metric] ?? 'Change');
}

function metricValue(value: number, unit: PetHistoryUnit): string {
    const amount = metricFormatter.value.format(value);
    if (unit === 'percent') return `${amount}%`;
    if (unit === 'coins') return t('{amount} coins', { amount });
    if (unit === 'gems') return t('{amount} gems', { amount });
    return t('{amount} points', { amount });
}

function delta(change: PetHistoryChange): string {
    return `${change.delta > 0 ? '+' : ''}${metricValue(change.delta, change.unit)}`;
}

function signedAmount(amount: number): string {
    return `${amount > 0 ? '+' : ''}${number(amount)}`;
}

function date(value: string): string {
    return new Intl.DateTimeFormat(locale.value, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(value));
}

function duration(seconds: number): string {
    const minutes = Math.floor(seconds / 60);
    const remainder = seconds % 60;
    return [
        minutes > 0 ? t('{minutes} min', { minutes: number(minutes) }) : '',
        remainder > 0 || minutes === 0
            ? t('{seconds} sec', { seconds: number(remainder) })
            : '',
    ]
        .filter(Boolean)
        .join(' ');
}
</script>

<template>
    <li
        class="pet-history-entry"
        :class="{ 'is-thought': entry.kind === 'thought' }"
    >
        <span class="pet-history-icon"
            ><component
                :is="entry.kind === 'thought' ? MessageCircle : History"
                :size="18"
                aria-hidden="true"
        /></span>
        <div class="pet-history-copy">
            <div class="pet-history-heading">
                <h3>{{ entry.title }}</h3>
                <time :datetime="entry.occurredAt">{{
                    date(entry.occurredAt)
                }}</time>
            </div>
            <p v-if="entry.message" class="pet-history-message">
                {{ entry.message }}
            </p>
            <div
                v-if="
                    entry.details.stage ||
                    entry.details.name ||
                    entry.details.diseaseName ||
                    entry.details.experienceAwarded ||
                    entry.details.durationSeconds !== undefined
                "
                class="pet-history-meta"
            >
                <span
                    v-if="entry.details.stage"
                    class="pet-history-stage"
                    :class="{
                        'is-completed': entry.details.stage === 'completed',
                    }"
                    >{{
                        entry.details.stage === 'completed'
                            ? t('Completed')
                            : t('Started')
                    }}</span
                >
                <span
                    v-if="
                        entry.details.name && entry.details.name !== entry.title
                    "
                    >{{ entry.details.name }}</span
                >
                <span v-if="entry.details.diseaseName"
                    ><Stethoscope :size="14" aria-hidden="true" />{{
                        entry.details.diseaseName
                    }}</span
                >
                <span
                    v-if="entry.details.experienceAwarded"
                    class="pet-history-experience"
                    ><Sparkles :size="14" aria-hidden="true" />{{
                        t('+{amount} XP', {
                            amount: number(entry.details.experienceAwarded),
                        })
                    }}</span
                >
                <span v-if="entry.details.durationSeconds !== undefined"
                    ><Clock3 :size="14" aria-hidden="true" />{{
                        t('Duration: {time}', {
                            time: duration(entry.details.durationSeconds),
                        })
                    }}</span
                >
            </div>
            <dl
                v-if="
                    entry.details.salePrice !== undefined ||
                    entry.details.coins ||
                    entry.details.gems
                "
                class="pet-history-changes"
            >
                <div v-if="entry.details.salePrice !== undefined">
                    <dt>{{ t('Sale price in coins') }}</dt>
                    <dd>
                        <strong>{{ number(entry.details.salePrice) }}</strong>
                    </dd>
                </div>
                <div v-if="entry.details.coins">
                    <dt>{{ t('Coins') }}</dt>
                    <dd>
                        <strong
                            :class="{
                                'is-gain': entry.details.coins > 0,
                                'is-loss': entry.details.coins < 0,
                            }"
                            >{{ signedAmount(entry.details.coins) }}</strong
                        >
                    </dd>
                </div>
                <div v-if="entry.details.gems">
                    <dt>{{ t('Gems') }}</dt>
                    <dd>
                        <strong
                            :class="{
                                'is-gain': entry.details.gems > 0,
                                'is-loss': entry.details.gems < 0,
                            }"
                            >{{ signedAmount(entry.details.gems) }}</strong
                        >
                    </dd>
                </div>
            </dl>
            <dl
                v-if="entry.details.changes?.length"
                class="pet-history-changes"
            >
                <div
                    v-for="(change, index) in entry.details.changes"
                    :key="index"
                >
                    <dt>{{ metricLabel(change) }}</dt>
                    <dd>
                        <strong
                            :class="{
                                'is-gain': change.delta > 0,
                                'is-loss': change.delta < 0,
                            }"
                            >{{ delta(change) }}</strong
                        >
                        <span
                            >{{ metricValue(change.before, change.unit) }}
                            →
                            {{ metricValue(change.after, change.unit) }}</span
                        >
                    </dd>
                </div>
            </dl>
        </div>
    </li>
</template>
