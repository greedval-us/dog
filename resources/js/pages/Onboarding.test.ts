import { App } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h } from 'vue';
import type { DefineComponent } from 'vue';
import { expect, it } from 'vite-plus/test';
import QuestHint from '@/components/QuestHint.vue';
import type { QuestHint as Hint, QuestJournal } from '@/types/onboarding';
import Onboarding from './Onboarding.vue';

const hint: Hint = {
    chapterId: 'friend',
    chapterTitle: 'Your first friend',
    stepId: 'adopt',
    title: 'Choose a breed',
    hint: 'Meet the dogs at the kennel.',
    url: '/kennel',
    anchor: 'kennel-breeds',
};
const journal: QuestJournal = {
    enrolled: true,
    enabled: false,
    selected: 'friend',
    chapters: [
        {
            id: 'friend',
            title: hint.chapterTitle,
            badge: 'First friendship',
            coins: 25,
            earned: false,
            steps: [
                { ...hint, id: 'adopt', status: 'pending' },
                {
                    ...hint,
                    id: 'play',
                    title: 'Play together',
                    status: 'skipped',
                },
            ],
        },
        {
            id: 'health',
            title: 'Health',
            badge: 'Thoughtful caretaker',
            coins: 25,
            earned: true,
            steps: [
                {
                    ...hint,
                    id: 'clinic',
                    title: 'Visit the clinic',
                    status: 'completed',
                },
            ],
        },
    ],
};

async function render(
    panel: () => ReturnType<typeof h>,
    url: string,
    locale = 'en',
) {
    const component = defineComponent({ setup: () => panel });
    return renderToString(
        createSSRApp({
            render: () =>
                h(App, {
                    initialComponent: component as DefineComponent,
                    initialPage: {
                        component: 'Onboarding',
                        url,
                        version: 'test',
                        rescuedProps: [],
                        flash: {},
                        rememberedState: {},
                        props: { locale, errors: {} },
                    },
                }),
        }),
    );
}

it('keeps journal actions available with hints turned off, distinguishes skipped steps and earned badges', async () => {
    const html = await render(
        () => h(Onboarding, { journal }),
        '/onboarding',
        'ru',
    );
    expect(html).toContain('Включить подсказки');
    expect(html).toContain('Вернуться к шагу');
    expect(html).toContain('Шагов выполнено: 0 из 2');
    expect(html).toContain('Глав пройдено: 1 из 2');
    expect(html).toContain('Награда получена');
    expect(html).toContain('Thoughtful caretaker');
    expect(html).toContain('href="/kennel?quest=adopt#kennel-breeds"');
    expect(html).not.toContain('Начать обучение');
});

it('offers enrollment before editing an existing player’s guide', async () => {
    const html = await render(
        () => h(Onboarding, { journal: { ...journal, enrolled: false } }),
        '/onboarding',
    );
    expect(html).toContain('Start the guide');
    expect(html).not.toContain('Skip step');
    expect(html).not.toContain('Resume step');
    expect(html).not.toContain('Select this chapter');
});

it('links a contextual prompt to the action on another page and the journal, without linking back to the current page', async () => {
    const renderHint = () => h(QuestHint, { hint });
    const dashboard = await render(renderHint, '/dashboard');
    expect(dashboard).toContain('href="/kennel?quest=adopt#kennel-breeds"');
    expect(dashboard).toContain('href="/onboarding"');
    expect(dashboard).toContain('Skip step');
    expect(dashboard).toContain('Turn off hints');
    const kennel = await render(renderHint, '/kennel?from=welcome');
    expect(kennel).not.toContain('Go to step');
});
