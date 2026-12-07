export interface QuestStep {
    id: string;
    title: string;
    hint: string;
    status: 'pending' | 'skipped' | 'completed';
    url: string;
    anchor: string | null;
}

export interface QuestChapter {
    id: string;
    title: string;
    badge: string;
    coins: number;
    earned: boolean;
    steps: QuestStep[];
}

export interface QuestJournal {
    enrolled: boolean;
    enabled: boolean;
    selected: string | null;
    chapters: QuestChapter[];
}

export interface QuestHint {
    chapterId: string;
    chapterTitle: string;
    stepId: string;
    title: string;
    hint: string;
    anchor: string | null;
    url: string;
}
