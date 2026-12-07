import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { hints, resume, select, skip } from '@/routes/onboarding';

export function useQuestActions() {
    const form = useForm({});

    function submit(
        route: ReturnType<
            typeof hints | typeof resume | typeof select | typeof skip
        >,
        data: { enabled?: boolean } = {},
    ) {
        if (form.processing) return;
        form.clearErrors();
        form.transform(() => data).submit(route.method, route.url, {
            preserveScroll: true,
            preserveState: true,
        });
    }

    return {
        processing: computed(() => form.processing),
        error: computed(
            () => Object.values(form.errors)[0] as string | undefined,
        ),
        setHints: (enabled: boolean) => submit(hints(), { enabled }),
        skipStep: (id: string) => submit(skip(id)),
        resumeStep: (id: string) => submit(resume(id)),
        selectChapter: (id: string) => submit(select(id)),
    };
}
