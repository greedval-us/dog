import type { DogStat } from '@/types/pet';
import type { EventExterior, EventTitle } from '@/types/game-event';

export type BreedingParent = {
    id: number;
    name: string;
    sex: 'male' | 'female';
    breed: string;
    breedName: string;
    coatColor: string;
    coatColorLabel: string;
    generation: number;
    stats: Record<DogStat, { value: number; potential: number }>;
    reason: string | null;
    cooldownUntil: string | null;
    exterior?: EventExterior;
    titles?: EventTitle[];
};

export type BreedingRules = {
    minLitterSize: number;
    maxLitterSize: number;
    startingPercent: number;
    coatGenerations: number;
    trainingThresholds: number[];
    neutralPercent: number;
    minBonusPercent: number;
    maxBonusPercent: number;
    maxPenaltyPercent: number;
    variationPercent: number;
};

export type BreedingForecast = {
    ownPair?: boolean;
    father: BreedingParent;
    mother: BreedingParent;
    ranges: { stat: DogStat; min: number; max: number }[];
    colors: { code: string; label: string; chance: number; rare: boolean }[];
    reason: string | null;
};

export type BreedingOfferKind = 'listing' | 'partner';

export type BreedingSelection = {
    petId: number | null;
    kind: BreedingOfferKind | null;
    partnerId: number | null;
};

export type BreedingOffer = {
    id: number;
    price: number;
    pet: BreedingParent;
};

export type BreedingPlayerOffer = BreedingOffer & {
    owner: { username: string };
};

export type BreedingOwnListing = {
    id: number;
    petId: number;
    price: number;
    isActive: boolean;
};

export type BreedingOfferPagination = {
    previousCursor: string | null;
    nextCursor: string | null;
};

export type Puppy = {
    id: number;
    name: string;
    ageMonths: number;
    breed: string;
    breedCode: string;
    illustration: string | null;
    sex: 'male' | 'female';
    coatColor: string;
    coatLabel: string;
    generation: number;
    potentials: Record<DogStat, number>;
    status: 'pending' | 'listed' | 'kennel';
    price: number | null;
    expiresAt: string;
    seller: { id: number; name: string; username: string } | null;
    exterior?: EventExterior;
    fatherId: number;
    motherId: number;
};

export type PuppyParentTitles = Record<number, EventTitle[]>;

export type PuppyPagination = {
    nextCursor: string | null;
    previousCursor: string | null;
};
