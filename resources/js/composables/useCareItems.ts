import { onUnmounted, ref } from 'vue';
import { careItems } from '@/routes';
import type {
    CareCategory,
    CareItem,
    CareItemSelection,
    CareOption,
} from '@/types/pet-care';

export type CareItemLoadStates = Partial<
    Record<CareCategory, 'loading' | 'failed'>
>;

export function useCareItems(
    selected: () => CareOption | undefined,
    selection: () => CareItemSelection,
) {
    const items = ref<CareItem[]>([]);
    const cursors = ref<Partial<Record<CareCategory, string | null>>>({});
    const states = ref<CareItemLoadStates>({});
    const requests = new Map<CareCategory, AbortController>();

    function cancel(): void {
        for (const controller of requests.values()) controller.abort();
        requests.clear();
        states.value = {};
    }

    function itemsFor(category: CareCategory): CareItem[] {
        const uses = selected()?.uses[category] ?? 1;
        return items.value.filter(
            (item) => item.category === category && item.remainingUses >= uses,
        );
    }

    async function loadCategory(
        option: CareOption,
        category: CareCategory,
    ): Promise<void> {
        const cursor = cursors.value[category];
        if (requests.has(category) || cursor === null) return;

        const controller = new AbortController();
        requests.set(category, controller);
        states.value[category] = 'loading';
        try {
            // Let a synchronous close or variant switch cancel before dispatch.
            await Promise.resolve();
            if (controller.signal.aborted) return;

            const response = await fetch(
                careItems.url({
                    query: {
                        category,
                        uses: option.uses[category] ?? 1,
                        cursor,
                    },
                }),
                {
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: controller.signal,
                },
            );
            if (!response.ok) {
                throw new Error(
                    `Care supplies request failed (${response.status})`,
                );
            }
            const page = (await response.json()) as {
                items: CareItem[];
                nextCursor: string | null;
            };
            if (requests.get(category) !== controller) return;
            const known = new Set(items.value.map((item) => item.id));
            for (const item of page.items) {
                if (known.has(item.id)) continue;
                known.add(item.id);
                items.value.push(item);
            }
            cursors.value[category] = page.nextCursor;
            const chosen = selection();
            if (
                option.requirements.includes(category) &&
                chosen[category] == null
            ) {
                const item = itemsFor(category)[0];
                if (item) chosen[category] = item.id;
            }
            delete states.value[category];
        } catch {
            if (requests.get(category) === controller) {
                states.value[category] = 'failed';
            }
        } finally {
            if (requests.get(category) === controller)
                requests.delete(category);
        }
    }

    async function load(category?: CareCategory): Promise<void> {
        const option = selected();
        const categories = [
            ...(option?.requirements ?? []),
            ...(option?.optional ?? []),
        ];
        if (category) {
            if (option && categories.includes(category)) {
                await loadCategory(option, category);
            }
            return;
        }

        cancel();
        items.value = [];
        cursors.value = {};
        if (option) {
            await Promise.all(
                categories.map((key) => loadCategory(option, key)),
            );
        }
    }

    onUnmounted(cancel);
    return { items, cursors, states, itemsFor, load, cancel };
}
