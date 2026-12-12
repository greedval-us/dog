import { useI18n } from '@/composables/useI18n';
import { formatAgeMonths } from '@/lib/petAge';

export function useBreedingMessages() {
    const { t, locale, number } = useI18n();
    const reason = (value: string | null): string | null => {
        if (!value) return null;
        const key = value.startsWith('breeding.errors.')
            ? value
            : 'breeding.errors.' + value;
        const translated = t(key);
        return translated === key
            ? t('Breeding is unavailable right now.')
            : translated;
    };
    const date = (value: string): string =>
        new Intl.DateTimeFormat(locale.value, {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        }).format(new Date(value));
    const puppyAge = (months: number) =>
        t('Age: {age}', { age: formatAgeMonths(months, locale.value) });
    const puppyStatsHint = (startingPercent: number) =>
        t(
            'Starting characteristics are {startingPercent}% of genetic potential. Age is counted from birth; care begins when the puppy comes home.',
            { startingPercent: number(startingPercent) },
        );
    const puppyDecision = (days: number) => {
        const duration = new Intl.NumberFormat(locale.value, {
            style: 'unit',
            unit: 'day',
            unitDisplay: 'long',
        }).format(days);
        return {
            label: t('Decide within {duration}', { duration }),
            description: t(
                'You have {duration} after birth to keep each puppy, sell it or send it to the kennel. Unclaimed puppies go to the kennel automatically.',
                { duration },
            ),
        };
    };
    return { reason, date, puppyAge, puppyStatsHint, puppyDecision };
}
