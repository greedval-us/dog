<script setup lang="ts">
import {
    ArrowLeft,
    ArrowRight,
    History,
    MessageCircle,
    RotateCcw,
} from '@lucide/vue';
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui';
import { useId } from 'vue';
import PetHistoryEntry from '@/components/PetHistoryEntry.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { usePetHistory } from '@/composables/usePetHistory';
import type { PlayerPet } from '@/types/pet';

const props = defineProps<{ pet: PlayerPet }>();
const { t } = useI18n();
const id = useId();
const {
    kind,
    period,
    periods,
    retentionDays,
    event,
    events,
    entries,
    nextCursor,
    previousCursor,
    currentCursor,
    busy,
    failed,
    thoughtsFailed,
    loadHistory,
    refresh,
} = usePetHistory(() => props.pet);
defineExpose({ refresh });
</script>

<template>
    <SurfaceCard
        :title="t('History')"
        :description="
            t('Your shared days: care, progress and your dog’s thoughts.')
        "
        class="pet-history"
    >
        <TabsRoot v-model="kind" class="pet-history-content">
            <TabsList
                class="pet-tabs pet-history-tabs"
                :aria-label="t('History sections')"
            >
                <TabsTrigger value="action" class="pet-tab" :disabled="busy">
                    <History :size="17" aria-hidden="true" />{{ t('Actions') }}
                </TabsTrigger>
                <TabsTrigger value="thought" class="pet-tab" :disabled="busy">
                    <MessageCircle :size="17" aria-hidden="true" />{{
                        t('Dog’s thoughts')
                    }}
                </TabsTrigger>
            </TabsList>
            <div class="pet-history-toolbar">
                <div class="pet-history-field">
                    <label :for="id + '-period'">{{ t('Period') }}</label>
                    <select
                        :id="id + '-period'"
                        v-model="period"
                        class="pet-history-select"
                        :disabled="busy"
                    >
                        <option
                            v-for="days in periods"
                            :key="days"
                            :value="days"
                        >
                            {{ t('Last {days} days', { days }) }}
                        </option>
                    </select>
                </div>
                <div v-if="kind === 'action'" class="pet-history-field">
                    <label :for="id + '-event'">{{ t('Action type') }}</label>
                    <select
                        :id="id + '-event'"
                        v-model="event"
                        class="pet-history-select"
                        :disabled="busy"
                    >
                        <option value="">{{ t('All actions') }}</option>
                        <option
                            v-for="option in events"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.name }}
                        </option>
                    </select>
                </div>
                <Button
                    variant="outline"
                    :disabled="busy"
                    :aria-busy="busy"
                    @click="refresh()"
                >
                    <RotateCcw :size="16" aria-hidden="true" />{{
                        t('Refresh history')
                    }}
                </Button>
            </div>
            <p v-if="retentionDays" class="pet-history-retention">
                {{
                    t('History is available for the last {days} days.', {
                        days: retentionDays,
                    })
                }}
            </p>
            <TabsContent
                :key="kind"
                :value="kind"
                class="pet-history-panel"
                :aria-busy="busy"
            >
                <p
                    v-if="thoughtsFailed && kind === 'thought'"
                    class="pet-history-error"
                    role="alert"
                >
                    {{
                        t(
                            'Could not update your dog’s thoughts. Try refreshing the history.',
                        )
                    }}
                </p>
                <div v-if="busy" class="pet-history-loading" role="status">
                    <span class="sr-only">{{ t('Loading history...') }}</span>
                    <span
                        v-for="index in 3"
                        :key="index"
                        class="pet-history-skeleton"
                        aria-hidden="true"
                    ></span>
                </div>
                <div v-else-if="failed" class="pet-history-empty" role="alert">
                    <p>{{ t('Could not load history. Please retry.') }}</p>
                    <Button
                        variant="outline"
                        @click="loadHistory(currentCursor)"
                        >{{ t('Retry') }}</Button
                    >
                </div>
                <div v-else-if="!entries.length" class="pet-history-empty">
                    <component
                        :is="kind === 'thought' ? MessageCircle : History"
                        :size="26"
                        aria-hidden="true"
                    />
                    <h3>
                        {{
                            kind === 'thought'
                                ? t('No thoughts during this period')
                                : t('No actions during this period')
                        }}
                    </h3>
                    <p>
                        {{
                            kind === 'thought'
                                ? t(
                                      'Your dog’s thoughts will appear here as you spend time together.',
                                  )
                                : t(
                                      'Feed, walk or train your dog to begin your shared history.',
                                  )
                        }}
                    </p>
                </div>
                <ol v-else class="pet-history-list">
                    <PetHistoryEntry
                        v-for="entry in entries"
                        :key="entry.id"
                        :entry="entry"
                    />
                </ol>
                <nav
                    v-if="!failed && (previousCursor || nextCursor)"
                    class="shop-pagination pet-history-pagination"
                    :aria-label="t('History pages')"
                >
                    <Button
                        v-if="previousCursor"
                        variant="outline"
                        :disabled="busy"
                        @click="loadHistory(previousCursor)"
                        ><ArrowLeft :size="17" aria-hidden="true" />{{
                            t('Newer entries')
                        }}</Button
                    >
                    <Button
                        v-if="nextCursor"
                        variant="outline"
                        :disabled="busy"
                        @click="loadHistory(nextCursor)"
                        >{{ t('Older entries')
                        }}<ArrowRight :size="17" aria-hidden="true"
                    /></Button>
                </nav>
            </TabsContent>
        </TabsRoot>
    </SurfaceCard>
</template>
