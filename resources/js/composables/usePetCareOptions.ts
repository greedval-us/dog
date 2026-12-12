import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import type { usePetCareActivity } from '@/composables/usePetCareActivity';
import {
    careEnergyCost,
    careGroupReason,
    careOptionReason,
} from '@/lib/petCareAvailability';
import { careModifiers } from '@/lib/petCarePreview';
import { careActions, careDuration } from '@/lib/petCarePresentation';
import type { PlayerPet } from '@/types/pet';
import type { CareGroup, CareOption, PetCare } from '@/types/pet-care';

export function usePetCareOptions(
    props: { care: PetCare; pet: PlayerPet },
    {
        now,
        secondsLeft,
        countdown,
        busyMessage,
    }: Pick<
        ReturnType<typeof usePetCareActivity>,
        'now' | 'secondsLeft' | 'countdown' | 'busyMessage'
    >,
) {
    const { t, number } = useI18n();
    const energyModifier = computed(
        () => careModifiers(props.care, now.value).energy_cost_percent ?? 0,
    );

    function firstVariant(group: CareGroup): string {
        const options = props.care.options.filter(
            (option) => option.group === group,
        );
        const available = options.find(
            (option) =>
                !careOptionReason(
                    option,
                    props.pet.energy.value,
                    energyModifier.value,
                ),
        );
        return (available ?? options[0])?.id ?? '';
    }

    function groupReason(value: CareGroup, option?: CareOption): string | null {
        return careGroupReason(
            {
                care: props.care,
                group: value,
                now: now.value,
                energy: props.pet.energy.value,
                modifier: energyModifier.value,
                busyMessage: busyMessage.value,
                option,
            },
            t,
        );
    }

    function actionStatus(remaining: number): string {
        if (props.care.blocked) return t('Unavailable');
        if (props.care.busy || props.care.working) return t('Busy');
        if (remaining)
            return t('Rest · {time}', { time: countdown(remaining) });
        return t('Check requirements');
    }

    const trainingOptions = computed(() =>
        props.care.options
            .filter((option) => option.group === 'training')
            .map((option) => ({
                id: option.id,
                label: option.label,
                statGains: option.statGains,
                duration: careDuration(option.duration, t),
                energy: number(
                    careEnergyCost(option.baseEnergy, energyModifier.value),
                ),
                reason: groupReason('training', option),
            })),
    );
    const actions = computed(() =>
        careActions.map((action) => {
            const reason = groupReason(action.group);
            const remaining = secondsLeft(props.care.cooldowns[action.group]);
            return {
                ...action,
                reason,
                remaining,
                status: reason ? actionStatus(remaining) : null,
            };
        }),
    );
    const actionHints = computed(() => {
        if (props.care.blocked || props.care.busy || props.care.working)
            return [];
        const hints = new Map<string, string[]>();
        for (const { reason, remaining, label } of actions.value) {
            if (!reason || remaining) continue;
            const labels = hints.get(reason) ?? [];
            labels.push(t(label));
            hints.set(reason, labels);
        }
        return [...hints].map(([reason, labels]) => ({
            reason,
            message: labels.join(' · ') + ': ' + reason,
        }));
    });

    return { trainingOptions, actions, actionHints, firstVariant };
}
