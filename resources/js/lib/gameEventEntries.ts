import type {
    EventDiscipline,
    EventDog,
    GameEventDetail,
    GameEventEntry,
    GameEventEntryProps,
    GameEventSummary,
} from '@/types/game-event';

export function entryWasWithdrawn(entry?: GameEventEntry | null): boolean {
    return entry?.status === 'cancelled' || entry?.status === 'withdrawn';
}

export function registrationPhase(
    event: GameEventSummary,
    now?: number,
): 'upcoming' | 'open' | 'closed' | undefined {
    if (event.status !== 'scheduled') return 'closed';
    if (now === undefined) return event.canRegister ? 'open' : undefined;
    if (now < Date.parse(event.opensAt)) return 'upcoming';
    return now < Date.parse(event.closesAt) ? 'open' : 'closed';
}

export function isExhibition(discipline: EventDiscipline): boolean {
    return ['conformation', 'progeny', 'couple', 'breeders'].includes(
        discipline,
    );
}

export function isMemberGroupRing(format?: string): boolean {
    return format === 'couple_ring' || format === 'breeders_ring';
}

export function isGroupRing(format?: string): boolean {
    return format === 'progeny_ring' || isMemberGroupRing(format);
}

export function allowsMultipleEntries({
    event,
    ownEntries,
}: GameEventEntryProps): boolean {
    return (
        Boolean(event.regulation) &&
        ownEntries !== undefined &&
        (event.discipline === 'conformation' ||
            isGroupRing(event.regulation?.format))
    );
}

export function entryForDog(
    props: GameEventEntryProps,
    petId: number | null,
): GameEventEntry | null {
    if (!allowsMultipleEntries(props)) return props.entry;
    return props.ownEntries?.find((entry) => entry.petId === petId) ?? null;
}

export function initialEntrySelection(props: GameEventEntryProps) {
    const { dogs, event, selectedPetId, ownEntries } = props;
    const requestedDog = dogs.find(
        (dog) => dog.id === selectedPetId && dog.isActive,
    );
    const needsClass =
        event.regulation &&
        event.discipline !== 'progeny' &&
        !isGroupRing(event.regulation.format);
    const firstDogId =
        requestedDog?.id ??
        dogs.find(
            (dog) =>
                dog.isActive &&
                !dog.preparation?.blockingReasons.length &&
                (!needsClass ||
                    dog.entryOptions?.some(
                        (option) => option.eligible !== false,
                    )),
        )?.id ??
        dogs.find((dog) => dog.isActive)?.id ??
        null;
    const initialEntry =
        requestedDog &&
        ((ownEntries?.length ?? 0) > 1 ||
            isMemberGroupRing(event.regulation?.format))
            ? entryForDog(props, requestedDog.id)
            : props.entry;

    return { initialEntry, firstDogId, requestedDogId: requestedDog?.id };
}

export function invalidGroupSelection(
    event: GameEventDetail,
    dog: EventDog | undefined,
    ids: number[] = [],
): boolean {
    if (!isMemberGroupRing(event.regulation?.format)) return false;
    const limits = event.memberLimits;
    const total = ids.length + 1;
    return (
        !limits ||
        total < limits.min ||
        total > limits.max ||
        new Set(ids).size !== ids.length ||
        ids.some(
            (id) =>
                id === dog?.id ||
                dog?.groupMembers?.find((member) => member.id === id)
                    ?.eligible !== true,
        )
    );
}

export function invalidOffspringSelection(
    event: GameEventSummary,
    dog: EventDog | undefined,
    ids: number[] = [],
): boolean {
    if (event.discipline !== 'progeny') return false;
    const { min, max } = event.offspringLimits;
    if (
        ids.length < min ||
        ids.length > max ||
        new Set(ids).size !== ids.length
    ) {
        return true;
    }

    const ring = event.regulation?.format === 'progeny_ring';
    return ids.some((id) => {
        const child = dog?.offspring.find((offspring) => offspring.id === id);
        return !child || (ring && child.eligible === false);
    });
}

export function groupEventEntries(entries: GameEventEntry[]) {
    const divisions = new Map<string, GameEventEntry[]>();
    for (const entry of entries) {
        const group = divisions.get(entry.division);
        if (group) group.push(entry);
        else divisions.set(entry.division, [entry]);
    }

    return [...divisions.entries()].map(
        ([division, participants]) =>
            [
                division,
                participants.sort(
                    (first, second) =>
                        (first.rank ?? Infinity) - (second.rank ?? Infinity),
                ),
            ] as const,
    );
}
