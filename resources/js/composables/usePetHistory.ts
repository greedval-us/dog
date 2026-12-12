import { router, useHttp } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { backgroundRequestHeaders } from '@/lib/backgroundRequests';
import { index } from '@/routes/pets/history';
import { store } from '@/routes/pets/thoughts';
import type { PlayerPet } from '@/types/pet';
import type {
    PetHistoryEntry,
    PetHistoryKind,
    PetHistoryPage,
    PetHistoryPeriod,
} from '@/types/pet-history';

export function usePetHistory(pet: () => PlayerPet) {
    const { locale } = useI18n();
    const kind = ref<PetHistoryKind>('action');
    const period = ref<PetHistoryPeriod>();
    const periods = ref<PetHistoryPeriod[]>([]);
    const retentionDays = ref<number>();
    const event = ref('');
    const entries = ref<PetHistoryEntry[]>([]);
    const events = ref<PetHistoryPage['events']>([]);
    const nextCursor = ref<string | null>(null);
    const previousCursor = ref<string | null>(null);
    const currentCursor = ref<string | null>(null);
    const initializing = ref(true);
    const loading = ref(false);
    const failed = ref(false);
    const thoughtsFailed = ref(false);
    const request = useHttp<Record<string, never>, PetHistoryPage>({});
    const thoughts = useHttp<Record<string, never>, void>({});
    const busy = computed(
        () => initializing.value || loading.value || thoughts.processing,
    );

    let alive = false;
    let loadGeneration = 0;
    let refreshGeneration = 0;

    async function loadHistory(
        cursor: string | null = null,
        background = false,
    ): Promise<void> {
        const generation = ++loadGeneration;
        request.cancel();
        currentCursor.value = cursor;
        loading.value = true;
        failed.value = false;
        try {
            const response = await request.get(
                index.url(pet().id, {
                    query: {
                        kind: kind.value,
                        period: period.value,
                        event:
                            kind.value === 'action'
                                ? event.value || undefined
                                : undefined,
                        cursor: cursor ?? undefined,
                    },
                }),
                background ? { headers: backgroundRequestHeaders } : undefined,
            );
            if (!alive || generation !== loadGeneration) return;
            entries.value = response.data;
            period.value ??= response.period;
            periods.value = response.periods;
            retentionDays.value = response.retentionDays;
            events.value = response.events;
            nextCursor.value = response.nextCursor;
            previousCursor.value = response.previousCursor;
        } catch {
            if (alive && generation === loadGeneration) failed.value = true;
        } finally {
            if (generation === loadGeneration) loading.value = false;
        }
    }

    async function refresh(): Promise<void> {
        const generation = ++refreshGeneration;
        ++loadGeneration;
        request.cancel();
        loading.value = false;
        thoughts.cancel();
        thoughtsFailed.value = false;
        try {
            await thoughts.post(store.url(pet().id), {
                onSuccess: (_, response) => {
                    if (
                        alive &&
                        generation === refreshGeneration &&
                        response.headers['x-doglive-thought-recorded'] === '1'
                    ) {
                        router.reload({
                            only: [
                                'onboarding',
                                'auth',
                                'systemNotificationUnreadCount',
                            ],
                            headers: backgroundRequestHeaders,
                        });
                    }
                },
            });
        } catch {
            if (alive && generation === refreshGeneration)
                thoughtsFailed.value = true;
        }
        if (alive && generation === refreshGeneration) await loadHistory();
    }

    watch([kind, period, event, locale], ([, days], [, previousDays]) => {
        if (previousDays === undefined && days !== undefined) return;
        if (!alive || initializing.value) return;
        ++refreshGeneration;
        thoughts.cancel();
        void loadHistory();
    });
    watch(pet, () => {
        if (alive && !initializing.value && !thoughts.processing)
            void loadHistory(currentCursor.value, true);
    });
    onMounted(async () => {
        alive = true;
        await refresh();
        if (alive) initializing.value = false;
    });
    onUnmounted(() => {
        alive = false;
        ++loadGeneration;
        ++refreshGeneration;
        request.cancel();
        thoughts.cancel();
    });

    return {
        kind,
        period,
        periods,
        retentionDays,
        event,
        events,
        entries,
        nextCursor,
        previousCursor,
        currentCursor,
        busy,
        failed,
        thoughtsFailed,
        loadHistory,
        refresh,
    };
}
