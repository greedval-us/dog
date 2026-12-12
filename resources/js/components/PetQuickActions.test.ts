import { App } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h } from 'vue';
import type { DefineComponent } from 'vue';
import { describe, expect, it } from 'vite-plus/test';
import PetQuickActions from './PetQuickActions.vue';
import type { PlayerPet } from '@/types/pet';
import type { PetCare } from '@/types/pet-care';

async function renderActions(
    locale: string,
    state: 'active' | 'finished' | 'idle',
    overrides: Partial<PetCare> = {},
) {
    const pet: PlayerPet = {
        id: 1,
        name: 'Rey',
        breed: 'Shepherd',
        sex: 'male',
        coatColor: 'black',
        size: 'large',
        generation: 1,
        description: null,
        bornAt: '2026-08-01',
        age: { months: 18, years: 1, remainingMonths: 6, stage: 'adult' },
        isPurebred: true,
        isFavorite: true,
        hasPedigree: false,
        lifecycle: {
            status: 'active',
            archivedAt: null,
            canRetire: false,
            retirementEligibleAt: '2026-11-01T00:00:00Z',
            automaticRetirementAt: '2027-02-01T00:00:00Z',
        },
        traits: [],
        states: {
            health: 100,
            energy: 100,
            satiety: 100,
            hydration: 100,
            mood: 100,
            cleanliness: 100,
            bond: 100,
        },
        energy: { value: 100, maximum: 100 },
        stats: {
            endurance: { value: 20, potential: 100 },
            speed: { value: 20, potential: 100 },
            strength: { value: 20, potential: 100 },
            agility: { value: 20, potential: 100 },
            obedience: { value: 20, potential: 100 },
            intelligence: { value: 20, potential: 100 },
        },
    };
    const care: PetCare = {
        token: 'next-action',
        modifierKeys: [],
        limits: {
            minimumModifier: -50,
            maximumModifier: 50,
            maximumItemBonus: 30,
            minimumTrainingNeed: 50,
        },
        buffs: [],
        debuffs: [],
        recentIncidents: [],
        serverNow: '2026-10-03T10:00:00Z',
        blocked: false,
        busy: state !== 'idle',
        working: false,
        cooldowns: {},
        options: [],
        active:
            state === 'idle'
                ? null
                : {
                      token: 'current-action',
                      label: 'Training',
                      startedAt: '2026-10-03T09:59:00Z',
                      endsAt:
                          state === 'finished'
                              ? '2026-10-03T10:00:00Z'
                              : '2026-10-03T10:02:00Z',
                      effects: {},
                      statGains: null,
                  },
        ...overrides,
    };
    const panels = defineComponent({
        setup: () => () =>
            h('main', [
                h(PetQuickActions, { pet, care }),
                h(PetQuickActions, { pet, care, trainingOnly: true }),
            ]),
    });
    const app = createSSRApp({
        render: () =>
            h(App, {
                initialComponent: panels as DefineComponent,
                initialPage: {
                    component: 'PetQuickActions',
                    url: '/dashboard',
                    version: 'test',
                    rescuedProps: [],
                    flash: {},
                    rememberedState: {},
                    props: { locale, errors: {}, pet, care },
                },
            }),
    });

    return renderToString(app);
}

const trainingOption: PetCare['options'][number] = {
    id: 'training:1',
    group: 'training',
    label: 'Run',
    duration: 30,
    cooldown: 10,
    energy: 7,
    baseEnergy: 10,
    grantedEffects: [],
    statusRecovery: {},
    optional: [],
    requirements: ['sports'],
    uses: { sports: 1 },
    effects: {},
    reason: null,
    reasonCode: null,
    gainsByQuality: {},
};

it.each([
    ['en', 'health, satiety and hydration of at least 60%.'],
    ['ru', 'здоровье, сытость и запас воды должны быть не ниже 60%.'],
])(
    'shows the minimum for all training needs and the refusal in %s',
    async (locale, explanation) => {
        const html = await renderActions(locale, 'idle', {
            limits: {
                minimumModifier: -50,
                maximumModifier: 50,
                maximumItemBonus: 30,
                minimumTrainingNeed: 60,
            },
            options: [
                {
                    ...trainingOption,
                    reasonCode: 'training_needs',
                    reason: 'Training requires health, satiety and hydration of at least :minimum%.',
                },
            ],
        });

        expect(html.match(/≥ 60%/g)).toHaveLength(3);
        expect(html).toContain(explanation);
    },
);

it.each([
    [0, 10],
    [1, 7],
])(
    'shows the current training cost when a discount has %i seconds left',
    async (remaining, cost) => {
        const html = await renderActions('en', 'idle', {
            modifierKeys: ['energy_cost_percent'],
            buffs: [
                {
                    code: 'rested',
                    name: { en: 'Rested' },
                    description: {},
                    kind: 'buff',
                    modifiers: { energy_cost_percent: -30 },
                    duration_seconds: 100,
                    expires_at:
                        Date.parse('2026-10-03T10:00:00Z') / 1000 + remaining,
                    condition_state: null,
                },
            ],
            options: [trainingOption],
        });

        expect(html).toContain(`aria-label="Energy: ${cost}"`);
        expect(html).toMatch(
            new RegExp(
                `aria-label="Energy: ${cost}"[^>]*>.*?</svg>\\s*${cost}</span>`,
                's',
            ),
        );
    },
);

describe('shared activity timer', () => {
    it.each(['en', 'ru'])(
        'shows the timer once when care and development are visible in %s',
        async (locale) => {
            const html = await renderActions(locale, 'active');
            const [carePanel, trainingPanel] = html.split('id="pet-training"');

            expect(html.match(/<progress\b/g)).toHaveLength(1);
            expect(carePanel).toContain('2:00');
            expect(trainingPanel).not.toContain('pet-care-progress');
        },
    );

    it.each(['en', 'ru'])(
        'shows completion feedback once when the timer has ended in %s',
        async (locale) => {
            const html = await renderActions(locale, 'finished');

            expect(html.match(/<progress\b/g)).toHaveLength(1);
            expect(html.match(/role="status"/g)).toHaveLength(1);
            expect(html).toContain(
                locale === 'ru' ? 'Завершаем…' : 'Finishing...',
            );
        },
    );

    it.each(['en', 'ru'])(
        'does not show an activity timer when the dog is idle in %s',
        async (locale) => {
            const html = await renderActions(locale, 'idle');

            expect(html).not.toContain('<progress');
            expect(html).not.toContain('pet-care-progress');
        },
    );
});
