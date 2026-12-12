<script setup lang="ts">
import { Dna, Sparkles } from '@lucide/vue';
import BreedingParentCard from '@/components/BreedingParentCard.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { useI18n } from '@/composables/useI18n';
import { statLabels } from '@/lib/petLabels';
import type { BreedingForecast, BreedingRules } from '@/types/breeding';

defineProps<{ forecast: BreedingForecast; rules: BreedingRules }>();
const { t, number } = useI18n();
</script>

<template>
    <SurfaceCard class="breeding-preview">
        <template #header
            ><h2 class="breeding-section-title">
                <Dna :size="22" aria-hidden="true" />{{ t('Puppy forecast') }}
            </h2></template
        >
        <div class="breeding-parents">
            <div>
                <h3 class="breeding-label">{{ t('Father') }}</h3>
                <BreedingParentCard :pet="forecast.father" />
            </div>
            <div>
                <h3 class="breeding-label">{{ t('Mother') }}</h3>
                <BreedingParentCard :pet="forecast.mother" />
            </div>
        </div>
        <div class="breeding-forecast-grid">
            <section>
                <h3>{{ t('Possible genetic potential') }}</h3>
                <dl class="breeding-ranges">
                    <div v-for="range in forecast.ranges" :key="range.stat">
                        <dt>{{ t(statLabels[range.stat]) }}</dt>
                        <dd>{{ number(range.min) }}–{{ number(range.max) }}</dd>
                    </div>
                </dl>
                <p class="field-hint">
                    {{
                        t(
                            'The forecast includes parental training and individual variation. Each puppy starts at {startingPercent}% of its own genetic potential.',
                            { startingPercent: number(rules.startingPercent) },
                        )
                    }}
                </p>
            </section>
            <section>
                <h3>{{ t('Coat color chances') }}</h3>
                <p class="field-hint">
                    {{
                        t(
                            'Coat chances reflect the colors of known ancestors across {generations} generations. A darker family line increases the chance of a dark coat.',
                            { generations: number(rules.coatGenerations) },
                        )
                    }}
                </p>
                <div
                    class="breeding-table-scroll"
                    tabindex="0"
                    :aria-label="t('Coat color chances')"
                >
                    <table class="breeding-color-table">
                        <caption class="sr-only">
                            {{
                                t('Coat color chances')
                            }}
                        </caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ t('Coat color') }}</th>
                                <th scope="col">{{ t('Chance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="color in forecast.colors"
                                :key="color.code"
                            >
                                <th scope="row">
                                    {{ color.label
                                    }}<span
                                        v-if="color.rare"
                                        class="breeding-rare"
                                        ><Sparkles
                                            :size="12"
                                            aria-hidden="true"
                                        />{{ t('Rare') }}</span
                                    >
                                </th>
                                <td>{{ number(color.chance) }}%</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
        <details class="breeding-genetics-note">
            <summary>{{ t('How training affects inheritance') }}</summary>
            <p>
                {{
                    t(
                        'Each training threshold ({thresholds}) adds {minBonus}–{maxBonus}% of the parent’s potential to their contribution. Below {neutral}%, the contribution gradually drops by up to {maxPenalty}%. Each puppy inherits the average of both parents’ contributions with a variation of ±{variation}%.',
                        {
                            thresholds: rules.trainingThresholds
                                .map((percent) => `${number(percent)}%`)
                                .join(', '),
                            minBonus: number(rules.minBonusPercent),
                            maxBonus: number(rules.maxBonusPercent),
                            neutral: number(rules.neutralPercent),
                            maxPenalty: number(rules.maxPenaltyPercent),
                            variation: number(rules.variationPercent),
                        },
                    )
                }}
            </p>
        </details>
        <slot />
    </SurfaceCard>
</template>
