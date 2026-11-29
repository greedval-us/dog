<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import ItemArtwork from '@/components/ItemArtwork.vue';
import ItemCharacteristics from '@/components/ItemCharacteristics.vue';
import { useI18n } from '@/composables/useI18n';
import type { InventoryItem } from '@/types/inventory';

defineProps<{ item: InventoryItem }>();
const { t, locale, number } = useI18n();
const date = (value: string) =>
    new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium' }).format(
        new Date(`${value}T12:00:00`),
    );
</script>

<template>
    <article class="inventory-item">
        <div class="shop-item-image">
            <ItemArtwork
                :src="item.imageUrl"
                :category="item.categoryCode"
                lazy
            />
        </div>
        <div class="inventory-item-body">
            <span class="shop-item-category">{{ item.category }}</span>
            <h3 class="shop-item-name">{{ item.name }}</h3>
            <p class="shop-item-uses">
                {{
                    item.competition
                        ? t(`events.slot.${item.competition.slot}`)
                        : t('Quality {value}', {
                              value: number(item.quality) + '/10',
                          })
                }}
            </p>
            <div class="inventory-durability">
                <div>
                    <label :for="`item-uses-${item.id}`">{{
                        t('Uses remaining')
                    }}</label
                    ><strong
                        >{{ number(item.remainingUses) }} /
                        {{ number(item.usageLimit) }}</strong
                    >
                </div>
                <progress
                    :id="`item-uses-${item.id}`"
                    :value="item.remainingUses"
                    :max="item.usageLimit"
                />
            </div>
            <details class="inventory-characteristics">
                <summary>
                    {{ t('Details')
                    }}<ChevronDown :size="16" aria-hidden="true" />
                </summary>
                <div class="inventory-item-meta">
                    <span class="inventory-instance">{{
                        t('Item #{number}', {
                            number: number(item.id),
                        })
                    }}</span>
                    <span v-if="item.acquiredAt" class="inventory-acquired">
                        {{
                            t('Acquired on {date}', {
                                date: date(item.acquiredAt),
                            })
                        }}
                    </span>
                </div>
                <ItemCharacteristics
                    v-if="
                        Object.keys(item.characteristics).length ||
                        Object.keys(item.bonuses).length ||
                        item.grantedEffects.length ||
                        item.risks.length ||
                        item.competition
                    "
                    :characteristics="item.characteristics"
                    :bonuses="item.bonuses"
                    :granted-effects="item.grantedEffects"
                    :risks="item.risks"
                    :competition="item.competition"
                />
            </details>
        </div>
    </article>
</template>
