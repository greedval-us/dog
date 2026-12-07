<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowRight,
    Award,
    Baby,
    BookHeart,
    BookOpen,
    BriefcaseBusiness,
    Check,
    ChevronDown,
    Coins,
    Footprints,
    GitBranch,
    GraduationCap,
    HeartPulse,
    House,
    PawPrint,
    Soup,
    Trophy,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { useI18n } from '@/composables/useI18n';
import { useQuestActions } from '@/composables/useQuestActions';
import { questDestination } from '@/lib/questHint';
import type { QuestChapter, QuestJournal } from '@/types/onboarding';

const badgeIcons: Record<string, typeof Award> = {
    'first-friend': PawPrint,
    supplies: Soup,
    'daily-care': Footprints,
    training: GraduationCap,
    health: HeartPulse,
    work: BriefcaseBusiness,
    'dog-story': BookHeart,
    events: Trophy,
    breeding: GitBranch,
    puppies: Baby,
    'kennel-management': House,
};
const badgeIcon = (id: string) => badgeIcons[id] ?? Award;

const props = defineProps<{ journal: QuestJournal }>();
const { t, number } = useI18n();
const { processing, error, setHints, skipStep, resumeStep, selectChapter } =
    useQuestActions();
const earned = computed(
    () => props.journal.chapters.filter((chapter) => chapter.earned).length,
);
const expanded = ref<string | null>(null);
watch(
    () => props.journal.selected,
    (selected) => {
        expanded.value =
            selected ??
            props.journal.chapters.find((chapter) => !chapter.earned)?.id ??
            props.journal.chapters[0]?.id ??
            null;
    },
    { immediate: true },
);
function chapterProgress(chapter: QuestChapter) {
    return t('{done} of {total} steps', {
        done: number(
            chapter.steps.filter((step) => step.status === 'completed').length,
        ),
        total: number(chapter.steps.length),
    });
}
</script>

<template>
    <div class="quest-journal">
        <Head :title="t('Quest journal')" />
        <Heading
            :title="t('Quest journal')"
            :description="
                t(
                    'Choose a chapter and complete its steps in the game to earn coins and a badge. You can come back to skipped steps here.',
                )
            "
        />
        <section class="quest-summary" :aria-label="t('Quest progress')">
            <div class="quest-summary-progress">
                <strong>{{
                    t('Chapters completed: {done} of {total}', {
                        done: number(earned),
                        total: number(journal.chapters.length),
                    })
                }}</strong>
                <progress
                    v-if="journal.chapters.length"
                    :value="earned"
                    :max="journal.chapters.length"
                    :aria-label="t('Chapters completed')"
                />
            </div>
            <div v-if="journal.enrolled" class="quest-controls">
                <span>{{
                    t(
                        journal.enabled
                            ? 'Game hints are on'
                            : 'Game hints are off',
                    )
                }}</span>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    :disabled="processing"
                    @click="setHints(!journal.enabled)"
                >
                    {{
                        t(journal.enabled ? 'Turn off hints' : 'Turn on hints')
                    }}
                </Button>
            </div>
            <div v-else class="quest-controls">
                <span>{{ t('Start the guide to save your progress.') }}</span>
                <Button
                    type="button"
                    size="sm"
                    :disabled="processing"
                    @click="setHints(true)"
                >
                    {{ t('Start the guide') }}
                </Button>
            </div>
        </section>
        <p v-if="error" role="alert" class="field-error">{{ error }}</p>
        <div class="quest-chapters">
            <section
                v-for="chapter in journal.chapters"
                :key="chapter.id"
                class="quest-chapter"
                :class="{
                    'quest-chapter-current': journal.selected === chapter.id,
                }"
            >
                <h2>
                    <button
                        type="button"
                        class="quest-chapter-toggle"
                        :aria-controls="'quest-chapter-' + chapter.id"
                        :aria-expanded="expanded === chapter.id"
                        @click="
                            expanded =
                                expanded === chapter.id ? null : chapter.id
                        "
                    >
                        <span class="quest-chapter-icon">
                            <component
                                :is="
                                    chapter.earned
                                        ? badgeIcon(chapter.id)
                                        : BookOpen
                                "
                                :size="21"
                                aria-hidden="true"
                            />
                        </span>
                        <span class="quest-chapter-name">
                            <strong>{{ chapter.title }}</strong>
                            <span
                                >{{ chapterProgress(chapter)
                                }}<template
                                    v-if="journal.selected === chapter.id"
                                >
                                    · {{ t('Selected chapter') }}</template
                                ></span
                            >
                        </span>
                        <span v-if="chapter.earned" class="quest-badge">
                            <component
                                :is="badgeIcon(chapter.id)"
                                :size="15"
                                aria-hidden="true"
                            />{{ chapter.badge }}
                        </span>
                        <ChevronDown
                            class="quest-chevron"
                            :size="18"
                            aria-hidden="true"
                        />
                    </button>
                </h2>
                <div
                    v-show="expanded === chapter.id"
                    :id="'quest-chapter-' + chapter.id"
                    class="quest-chapter-body"
                >
                    <div class="quest-reward">
                        <strong>{{
                            t(
                                chapter.earned
                                    ? 'Reward received'
                                    : 'Chapter reward',
                            )
                        }}</strong>
                        <span
                            ><Coins :size="16" aria-hidden="true" />{{
                                t('{amount} coins', {
                                    amount: number(chapter.coins),
                                })
                            }}</span
                        >
                        <span
                            ><component
                                :is="badgeIcon(chapter.id)"
                                :size="16"
                                aria-hidden="true"
                            />{{ chapter.badge }}</span
                        >
                    </div>
                    <Button
                        v-if="
                            journal.enrolled &&
                            !chapter.earned &&
                            journal.selected !== chapter.id
                        "
                        type="button"
                        size="sm"
                        variant="secondary"
                        :disabled="processing"
                        @click="selectChapter(chapter.id)"
                    >
                        {{ t('Select this chapter') }}
                    </Button>
                    <ol class="quest-steps">
                        <li
                            v-for="(step, i) in chapter.steps"
                            :key="step.id"
                            :class="{
                                'quest-step-done': step.status === 'completed',
                            }"
                        >
                            <span class="quest-step-number" aria-hidden="true">
                                <Check
                                    v-if="step.status === 'completed'"
                                    :size="15"
                                />
                                <template v-else>{{ number(i + 1) }}</template>
                            </span>
                            <div class="quest-step-content">
                                <h3>{{ step.title }}</h3>
                                <span
                                    v-if="step.status !== 'pending'"
                                    class="quest-status"
                                >
                                    {{
                                        t(
                                            step.status === 'completed'
                                                ? 'Step completed'
                                                : 'Step skipped',
                                        )
                                    }}
                                </span>
                                <p>{{ step.hint }}</p>
                                <div
                                    v-if="
                                        journal.enrolled &&
                                        step.status !== 'completed'
                                    "
                                    class="quest-actions"
                                >
                                    <Button
                                        v-if="step.status === 'skipped'"
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        :disabled="processing"
                                        @click="resumeStep(step.id)"
                                    >
                                        {{ t('Resume step') }}
                                    </Button>
                                    <template v-else>
                                        <Button
                                            as-child
                                            size="sm"
                                            variant="secondary"
                                        >
                                            <Link
                                                :href="
                                                    questDestination(
                                                        step,
                                                        step.id,
                                                    )
                                                "
                                                :aria-label="
                                                    t('Go to step: {title}', {
                                                        title: step.title,
                                                    })
                                                "
                                            >
                                                {{ t('Go to step')
                                                }}<ArrowRight
                                                    :size="15"
                                                    aria-hidden="true"
                                                />
                                            </Link>
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            :disabled="processing"
                                            @click="skipStep(step.id)"
                                            >{{ t('Skip step') }}</Button
                                        >
                                    </template>
                                </div>
                            </div>
                        </li>
                    </ol>
                </div>
            </section>
        </div>
    </div>
</template>
