export type PlayerCareerStatistics = {
    competitionStarts: number;
    competitionPodiums: number;
    competitionWins: number;
    exhibitionStarts: number;
    exhibitionPodiums: number;
    exhibitionWins: number;
    agilityWins: number;
    noseworkWins: number;
    canicrossWins: number;
    conformationWins: number;
    progenyStarts: number;
    progenyWins: number;
    coupleWins: number;
    breedersWins: number;
    weeklyEventWins: number;
    monthlyEventWins: number;
    titlesCount: number;
    titledDogsCount: number;
    eventPrizeCoins: number;
    eventFeesCoins: number;
    littersStarted: number;
    littersBorn: number;
    puppiesBorn: number;
    puppiesKept: number;
    puppiesPurchased: number;
    puppiesSold: number;
    puppySalesCoins: number;
    titledOffspring: number;
    ammunitionPurchases: number;
};

export type PlayerProfile = {
    name: string;
    username: string;
    avatarVersion: string | null;
    bio: string | null;
    level: number;
    experience: string;
    progress: {
        levelExperience: string;
        requiredExperience: string;
        remainingExperience: string;
        percent: number;
        nextLevel: number;
    };
    statistics: PlayerCareerStatistics & {
        actionsCount: number;
        feedingCount: number;
        wateringCount: number;
        playCount: number;
        groomingCount: number;
        restCount: number;
        skillLessonsCount: number;
        workCount: number;
        veterinaryCount: number;
        activeDays: number;
        lastActionAt: string | null;
    };
    dogsCount: number;
    exhibitionWins: number;
    competitionWins: number;
    walksCount: number;
    trainingsCount: number;
    joinedAt: string | null;
};

export type PlayerDog = {
    id: number;
    name: string;
    breed: string;
    portraitId: number | null;
    backgroundId: number | null;
};

export type AvatarLimits = {
    max_kilobytes: number;
    max_dimension: number;
    stored_dimension: number;
};

export type BoardingPlan = 'off' | 'cheap' | 'premium';

export type BoardingSettings = {
    plan: BoardingPlan;
    inactivitySeconds: number;
    hourlyPrices: { cheap: number; premium: number };
    hourlyDecay: {
        cheap: { bond: number; mood: number; statMultiplier: number };
        premium: { bond: number; mood: number; statPerHour: number };
    };
};

export type DailyWork = {
    completedToday: boolean;
    canWork: boolean;
    progress: number;
    streakLength: number;
    serverNow: string;
    resetsAt: string;
    timezone: string;
    earnedCoins: number;
    earnedGems: number;
    jobs: {
        id: number;
        name: string;
        description: string;
        coins: number;
        gems: number;
    }[];
};
