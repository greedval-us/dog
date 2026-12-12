import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';

export function useGameEventTime() {
    const page = usePage();
    const { locale, t } = useI18n();
    function formatter(options: Intl.DateTimeFormatOptions) {
        const format = computed(
            () =>
                new Intl.DateTimeFormat(locale.value, {
                    day: 'numeric',
                    timeZone: page.props.eventTimezone,
                    ...options,
                }),
        );

        return (value: string) => format.value.format(new Date(value));
    }
    const time = { hour: '2-digit', minute: '2-digit' } as const;

    return {
        timezone: computed(() => t(page.props.eventTimezone)),
        date: formatter({ month: 'long', ...time }),
        shortDate: formatter({ month: 'short', ...time }),
        awardDate: formatter({ month: 'short', year: 'numeric' }),
    };
}
