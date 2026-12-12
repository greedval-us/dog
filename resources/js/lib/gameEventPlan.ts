import { isMemberGroupRing } from '@/lib/gameEventEntries';
import type {
    EventDecision,
    EventDog,
    GameEventEntry,
    GameEventPlan,
    GameEventSummary,
} from '@/types/game-event';

const balancedStages: EventDecision[] = ['balanced', 'balanced', 'balanced'];
export const classificationKeys = [
    'exhibition_class',
    'sport_class',
    'program',
    'test_type',
    'handler_category',
] as const;

function historicalClassificationKeys(
    event: GameEventSummary,
): readonly (typeof classificationKeys)[number][] {
    switch (event.discipline) {
        case 'conformation':
            return ['exhibition_class'];
        case 'agility':
            return ['sport_class'];
        case 'nosework':
            return event.regulation?.format === 'odor_test'
                ? ['sport_class', 'program', 'test_type']
                : ['sport_class', 'program'];
        case 'canicross':
            return ['sport_class', 'handler_category'];
        case 'progeny':
        case 'couple':
        case 'breeders':
            return [];
    }
}

export function setEntryClassification(
    plan: GameEventPlan,
    classification: Partial<GameEventPlan> = {},
): void {
    for (const key of classificationKeys) {
        if (classification[key]) plan[key] = classification[key];
        else delete plan[key];
    }
}

export function defaultEntryOption(dog: EventDog | undefined) {
    const options = dog?.entryOptions;
    return (
        options?.find(
            (option) =>
                option.key === dog?.defaultEntryOption &&
                option.eligible !== false,
        ) ?? options?.find((option) => option.eligible !== false)
    );
}

export function createEventPlan(
    event: GameEventSummary,
    entry: GameEventEntry | null,
    dog: EventDog | undefined,
    requestedOptionKey?: string | null,
): GameEventPlan {
    if (event.discipline === 'progeny') {
        return {
            stages: [...balancedStages],
            offspring_ids: [...(entry?.plan.offspring_ids ?? [])],
        };
    }

    if (isMemberGroupRing(event.regulation?.format)) {
        return {
            stages: [...(entry?.plan.stages ?? balancedStages)],
            member_ids: [...(entry?.plan.member_ids ?? [])],
        };
    }

    const stages =
        entry?.plan.stages ??
        (event.regulation
            ? event.stages.map(() => 'balanced' as const)
            : balancedStages);
    const plan: GameEventPlan = { stages: [...stages] };
    if (!event.regulation) {
        if (event.discipline === 'conformation') {
            plan.exhibition_class =
                entry?.plan.exhibition_class ?? dog?.defaultClass ?? undefined;
        }
        return plan;
    }

    if (entry) {
        const options = dog?.entryOptions;
        const keys = options?.length
            ? classificationKeys.filter((key) =>
                  options.some((option) => option.plan[key] !== undefined),
              )
            : historicalClassificationKeys(event);
        for (const key of keys) {
            if (entry.plan[key]) plan[key] = entry.plan[key];
        }
        return plan;
    }
    const requestedOption = dog?.entryOptions?.find(
        (option) =>
            option.key === requestedOptionKey && option.eligible !== false,
    );
    setEntryClassification(
        plan,
        requestedOption?.plan ?? defaultEntryOption(dog)?.plan,
    );
    return plan;
}
