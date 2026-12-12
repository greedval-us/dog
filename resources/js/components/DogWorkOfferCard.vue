<script setup lang="ts">
import {
    BriefcaseBusiness,
    Clock,
    Coins,
    Gem,
    LoaderCircle,
    Users,
    Zap,
} from '@lucide/vue';
import HelpHint from '@/components/HelpHint.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import type { DogWorkOffer } from '@/types/dog-work';

defineProps<{ offer: DogWorkOffer; disabled: boolean; starting: boolean }>();
const emit = defineEmits<{ start: [] }>();
const { t, number } = useI18n();
const statusLabels: Record<NonNullable<DogWorkOffer['status']>, string> = {
    completed: 'Completed',
    cancelled: 'Cancelled',
    started: 'In progress',
};
</script>

<template>
    <SurfaceCard class="dog-work-job" :title="offer.name">
        <template #header>
            <div class="page-heading-with-help">
                <h2>{{ offer.name }}</h2>
                <HelpHint v-if="offer.description" :text="offer.description" />
            </div>
        </template>
        <dl class="dog-work-details">
            <div>
                <dt>{{ t('Required skill') }}</dt>
                <dd>
                    {{ offer.skill }} ·
                    {{ t('Level {level}', { level: offer.skillLevel }) }}
                </dd>
            </div>
            <div>
                <dt>{{ t('Duration') }}</dt>
                <dd>
                    <Clock :size="16" aria-hidden="true" />{{
                        offer.duration < 60
                            ? t('{seconds} sec', {
                                  seconds: number(offer.duration),
                              })
                            : t('{minutes} min', {
                                  minutes: number(offer.duration / 60),
                              })
                    }}
                </dd>
            </div>
            <div>
                <dt>{{ t('Energy cost') }}</dt>
                <dd>
                    <Zap :size="16" aria-hidden="true" />{{
                        number(offer.energy)
                    }}
                </dd>
            </div>
            <div>
                <dt>{{ t('Places left') }}</dt>
                <dd>
                    <Users :size="16" aria-hidden="true" />{{
                        number(offer.places)
                    }}
                    / {{ number(offer.limit) }}
                </dd>
            </div>
        </dl>
        <div class="dog-work-job-footer">
            <span class="player-work-reward"
                ><Coins :size="18" aria-hidden="true" />{{
                    number(offer.coins)
                }}
                <template v-if="offer.gems"
                    ><Gem :size="18" aria-hidden="true" />{{
                        number(offer.gems)
                    }}</template
                >
            </span>
            <Button
                :disabled="disabled || Boolean(offer.reason)"
                @click="emit('start')"
            >
                <LoaderCircle
                    v-if="starting"
                    class="busy-spinner"
                    :size="17"
                    aria-hidden="true"
                />
                <BriefcaseBusiness v-else :size="17" aria-hidden="true" />
                {{
                    t(
                        offer.status
                            ? statusLabels[offer.status]
                            : starting
                              ? 'Starting...'
                              : 'Take job',
                    )
                }}
            </Button>
        </div>
        <p v-if="offer.reason" class="dog-work-reason">
            {{ t(offer.reason) }}
        </p>
    </SurfaceCard>
</template>
