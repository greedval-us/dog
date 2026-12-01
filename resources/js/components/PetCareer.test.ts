import { App } from '@inertiajs/vue3';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h } from 'vue';
import type { DefineComponent } from 'vue';
import { expect, it } from 'vite-plus/test';
import PetCareer from './PetCareer.vue';
import type { PetCareer as PetCareerData } from '@/types/pet-career';

function careerFixture(): PetCareerData {
    return {
        petId: 7,
        summary: {
            competitionStarts: 3,
            competitionWins: 2,
            exhibitionStarts: 1,
            exhibitionWins: 0,
            podiums: 2,
            cups: 1,
        },
        titles: [
            {
                name: 'Agility champion',
                discipline: 'agility',
                frequency: 'weekly',
                count: 2,
                awardedAt: '2026-10-04T12:00:00Z',
                eventId: 42,
            },
        ],
        results: {
            entries: [
                {
                    id: 5,
                    eventId: 42,
                    kind: 'competition',
                    discipline: 'agility',
                    frequency: 'weekly',
                    division: 'large',
                    divisionLabel: 'Large dogs',
                    rank: 1,
                    prize: 175,
                    completedAt: '2026-10-04T12:00:00Z',
                    petName: 'Rey',
                    eliminated: false,
                },
                {
                    id: 3,
                    eventId: 40,
                    kind: 'competition',
                    discipline: 'nosework',
                    frequency: 'daily',
                    division: 'large',
                    divisionLabel: 'Large dogs',
                    rank: 1,
                    prize: 0,
                    completedAt: '2026-10-03T12:00:00Z',
                    petName: 'Rey',
                    eliminated: true,
                },
            ],
            nextCursor: 'older',
            previousCursor: null,
        },
    };
}

async function renderCareer(locale: string, career: PetCareerData) {
    const panel = defineComponent({
        setup: () => () => h(PetCareer, { petId: career.petId, career }),
    });
    return renderToString(
        createSSRApp({
            render: () =>
                h(App, {
                    initialComponent: panel as DefineComponent,
                    initialPage: {
                        component: 'Dashboard',
                        url: `/dashboard?pet=${career.petId}`,
                        version: 'test',
                        flash: {},
                        rescuedProps: [],
                        rememberedState: {},
                        props: { locale, errors: {}, career },
                    },
                }),
        }),
    );
}

it.each(['en', 'ru'])(
    'shows actual grouped awards and linked results, without a winner’s place for elimination in %s',
    async (locale) => {
        const html = await renderCareer(locale, careerFixture());

        expect(html).toContain('Agility champion');
        expect(html).toContain(
            locale === 'ru' ? 'Награждений: 2' : 'Awarded 2 times',
        );
        expect(html).toContain('href="/game-events/42"');
        expect(html).toContain('href="/game-events/40"');
        expect(html).toContain('Large dogs');
        expect(html).toContain(locale === 'ru' ? '175 монет' : '175 coins');
        expect(html).toContain(
            locale === 'ru'
                ? '<dt>Кубки еженедельных событий</dt><dd>1</dd>'
                : '<dt>Weekly event cups</dt><dd>1</dd>',
        );
        expect(html).toContain(
            locale === 'ru' ? 'Снятие с дистанции' : 'Eliminated',
        );
        expect(html.match(/class="pet-career-place"/g)).toHaveLength(2);
        expect(html.match(/is-winner/g)).toHaveLength(1);
        expect(html).toContain(
            locale === 'ru' ? 'Ранние записи' : 'Older entries',
        );
    },
);

it.each([7, 8])(
    'opens the exhibition protocol for dog %s from its result and award',
    async (petId) => {
        const career = careerFixture();
        career.petId = petId;
        career.titles[0] = {
            ...career.titles[0],
            name: 'CAC',
            discipline: 'conformation',
            kind: 'certificate',
        };
        career.results.entries[0] = {
            ...career.results.entries[0],
            kind: 'exhibition',
            discipline: 'conformation',
            division: 'open:breed-3:male',
            divisionLabel: 'Open · Labrador Retriever · Male',
        };

        const html = await renderCareer('en', career);
        const links = Array.from(
            html.matchAll(/href="(\/game-events\/42[^"]*)"/g),
            ([, href]) => href,
        );
        const expectedLink = `/game-events/42?pet=${petId}`;

        expect(links).toEqual([expectedLink, expectedLink]);
    },
);

it.each(['en', 'ru'])(
    'labels certificates and championship titles separately and never promises a title for every win in %s',
    async (locale) => {
        const career = careerFixture();
        career.titles = [
            {
                ...career.titles[0],
                name: 'CACAg',
                code: 'CACAg',
                kind: 'certificate',
                classKey: 'a3',
            },
            {
                ...career.titles[0],
                name: 'International Agility Champion',
                code: 'CIAG',
                kind: 'championship',
                count: 1,
                classKey: null,
            },
        ];
        career.results.entries[0].rank = null;

        const html = await renderCareer(locale, career);

        expect(html).toContain(
            locale === 'ru' ? 'Сертификаты' : 'Certificates',
        );
        expect(html).toContain(
            locale === 'ru' ? 'Чемпионские титулы' : 'Championship titles',
        );
        expect(html).toContain('CACAg');
        expect(html).toContain('International Agility Champion');
        expect(html).not.toContain('Place 0');
        career.titles = [];
        const emptyAwards = await renderCareer(locale, career);
        expect(emptyAwards).not.toContain(
            'A first-place finish earns a title.',
        );
        expect(emptyAwards).not.toContain('Первое место приносит титул.');
    },
);

it.each(['en', 'ru'])(
    'explains a first career and links to registration in %s',
    async (locale) => {
        const career = careerFixture();
        career.titles = [];
        career.results.entries = [];
        career.results.nextCursor = null;
        const html = await renderCareer(locale, career);

        expect(html).toContain(
            locale === 'ru'
                ? 'Здесь начинается карьера собаки'
                : 'Your dog’s career starts here',
        );
        expect(html).toContain('href="/game-events"');
        expect(html).not.toContain('pet-career-result-list');
    },
);

it.each(['en', 'ru'])(
    'shows the document count supporting a scoped diploma in %s',
    async (locale) => {
        const career = careerFixture();
        career.titles[0] = {
            ...career.titles[0],
            kind: 'championship',
            scopeKey: 'region:moscow:issue:proof',
            sourceCount: 3,
        };

        const html = await renderCareer(locale, career);

        expect(html).toContain(
            locale === 'ru'
                ? 'Документов в основании: 3'
                : 'Supporting documents: 3',
        );
    },
);

it.each(['en', 'ru'])(
    'shows title goals before a dog has earned any award or completed an event in %s',
    async (locale) => {
        const career = careerFixture();
        career.titles = [];
        career.results.entries = [];
        career.titleProgress = {
            generatedAt: '2026-10-20T12:00:00Z',
            goals: [
                {
                    key: 'conformation:junior',
                    code: 'JCH_RUS',
                    name: 'Junior champion target',
                    discipline: 'conformation',
                    scopeLabel: null,
                    status: 'in_progress',
                    repeatable: false,
                    earnedCount: 0,
                    summary: 'Earn three junior certificates.',
                    paths: [],
                },
            ],
        };

        const html = await renderCareer(locale, career);

        expect(html).toContain(
            locale === 'ru' ? 'Прогресс титулов' : 'Title progress',
        );
        expect(html).toContain('Junior champion target');
        expect(html).toContain('Earn three junior certificates.');
    },
);
