import type { Directive } from 'vue';
import type { Auth } from '@/types/auth';
import type { QuestHint } from '@/types/onboarding';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            locale: 'ru' | 'en';
            locales: Record<'ru' | 'en', string>;
            eventTimezone: string;
            maxSkillLevel: number;
            auth: Auth;
            sidebarOpen: boolean;
            systemNotificationUnreadCount: number;
            onboarding?: { enabled: boolean; hint: QuestHint | null } | null;
            onboardingVisit?: QuestHint | null;
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
