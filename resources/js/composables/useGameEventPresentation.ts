import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { useGameEventTime } from '@/composables/useGameEventTime';
import type { CompetitionGear } from '@/types/competition-gear';
import type { EventDiscipline, GameEventSummary } from '@/types/game-event';

const legacyShowWeights = { exteriorWeight: 0.8, presentationWeight: 0.2 };

const decisionLabels: Record<string, string> = {
    careful: 'Careful',
    balanced: 'Balanced',
    bold: 'Bold',
};

export function useGameEventPresentation() {
    const { locale, t, number } = useI18n();
    const { date, timezone } = useGameEventTime();
    const decimalFormatter = computed(
        () => new Intl.NumberFormat(locale.value, { maximumFractionDigits: 2 }),
    );
    const presentationPoints = (
        weight = legacyShowWeights.presentationWeight,
    ) => number(weight * 100);

    return {
        date,
        timezone,
        decimal: (value: number) => decimalFormatter.value.format(value),
        stageLabel: (key: string) => t(`events.stage.${key}`),
        optionLabel: (
            discipline: EventDiscipline,
            key: string,
            choice: string,
        ) => {
            const translation = `events.option.${discipline}.${key}.${choice}`;
            const label = t(translation);
            return label !== translation
                ? label
                : t(decisionLabels[choice] ?? choice);
        },
        phaseLabel: (phase: string) =>
            t(
                phase === 'preparation'
                    ? 'Preparation only'
                    : 'During the performance',
            ),
        gearDescription: (gear: CompetitionGear) =>
            typeof gear.description === 'string'
                ? gear.description
                : (gear.description?.[locale.value] ?? gear.description?.en),
        modifier: (value: number) =>
            `${value > 0 ? '+' : ''}${number(value * 100)}%`,
        showJudging: (
            event: Pick<
                GameEventSummary,
                'exteriorWeight' | 'presentationWeight'
            >,
            showPresentationEffects: boolean,
        ) =>
            t(
                showPresentationEffects
                    ? 'events.judging.movement'
                    : 'events.judging.base',
                {
                    exterior: number(
                        (event.exteriorWeight ??
                            legacyShowWeights.exteriorWeight) * 100,
                    ),
                    presentation: presentationPoints(event.presentationWeight),
                },
            ),
        equipmentHelp: (
            showPresentationEffects: boolean,
            presentationWeight?: number,
        ) =>
            showPresentationEffects
                ? t('events.judging.equipment', {
                      limit: presentationPoints(presentationWeight),
                  })
                : t(
                      'Precision lowers the base error risk in percentage points. Focus adds starting focus points. Pace affects time; stamina reduces fatigue gained at each stage.',
                  ),
        modifierEffect: (
            key: string,
            value: number,
            movementPresentation = false,
        ) => {
            const signed = (value: number) =>
                `${value > 0 ? '+' : ''}${decimalFormatter.value.format(value)}`;
            if (key === 'precision')
                return t('Base error risk: {value} pp', {
                    value: signed(-value * 100),
                });
            if (key === 'focus')
                return t('Focus: {value} points', {
                    value: signed(value * 100),
                });
            if (key === 'pace' && movementPresentation)
                return t('Movement presentation: {value}%', {
                    value: signed(value * 100),
                });
            return `${t(`events.modifier.${key}`)} ${signed(value * 100)}%`;
        },
    };
}
