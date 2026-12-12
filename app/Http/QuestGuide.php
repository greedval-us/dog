<?php

namespace App\Http;

use App\Models\GameEvent;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Onboarding\QuestCatalog;
use App\Modules\Onboarding\QuestJournal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;

/**
 * @phpstan-import-type QuestStep from QuestCatalog
 * @phpstan-import-type JournalState from QuestJournal
 *
 * @phpstan-type Candidate array{chapterId:string, chapterTitle:string, stepId:string, step:QuestStep}
 */
final class QuestGuide
{
    public function __construct(private QuestJournal $journal) {}

    /** @return array<string, mixed> */
    public function page(User $user): array
    {
        $this->journal->reconcileUnlockedSlot($user);
        $state = $this->journal->journal($user);
        $dogId = $this->activeDogId($user);
        $chapters = [];
        foreach (QuestCatalog::chapters() as $id => $chapter) {
            $steps = [];
            foreach ($chapter['steps'] as $stepId => $step) {
                $status = match (true) {
                    in_array($stepId, $state['completed'], true) => 'completed',
                    in_array($stepId, $state['skipped'], true) => 'skipped',
                    default => 'pending',
                };
                $steps[] = [
                    'id' => $stepId,
                    ...$this->step($user, $step, $dogId),
                    'status' => $status,
                ];
            }
            $chapters[] = [
                'id' => $id, 'title' => $this->text($chapter['title']), 'badge' => $this->text($chapter['badge']),
                'coins' => $chapter['coins'], 'earned' => in_array($id, $state['earned'], true), 'steps' => $steps,
            ];
        }

        return ['enrolled' => $user->onboarding_journal !== null, 'enabled' => $state['enabled'], 'selected' => $state['selected'], 'chapters' => $chapters];
    }

    /** @return array<string, mixed>|null */
    public function contextualHint(User $user, Request $request): ?array
    {
        $route = $request->route()?->getName();
        if ($user->onboarding_journal === null || $route === null || ! $this->ownPage($user, $request)) {
            return null;
        }

        $beforeVisit = $user->onboarding_journal;
        if ($this->isPageVisit($request)) {
            $this->journal->reconcileUnlockedSlot($user);
            $this->journal->record($user, 'view:'.$route);
        }

        $state = $this->journal->journal($user);
        if (! $state['enabled']) {
            return null;
        }

        $newlyCompleted = array_diff($state['completed'], $beforeVisit['completed'], $beforeVisit['skipped']);
        ['choice' => $choice, 'local' => $local] = $this->selectHint($request, $route, $state, $newlyCompleted);
        if ($choice === null) {
            return null;
        }
        ['chapterId' => $chapterId, 'chapterTitle' => $title, 'stepId' => $stepId, 'step' => $step] = $choice;

        $dogId = $step['requiresDog'] ? $this->activeDogId($user) : null;
        $detail = $this->step($user, $step, $dogId);
        if (! $local && $detail['url'] === $request->getPathInfo()) {
            return null;
        }
        $event = $request->route('gameEvent');
        if ($event instanceof GameEvent && $dogId !== null && $stepId === 'enter-event'
            && $event->registrationOpenAt(now())) {
            $detail['url'] = $request->getPathInfo();
        }

        return ['chapterId' => $chapterId, 'chapterTitle' => $this->text($title), 'stepId' => $stepId, ...$detail];
    }

    private function isPageVisit(Request $request): bool
    {
        return $request->isMethod('GET')
            && ! $request->hasHeader('X-Inertia-Partial-Component')
            && ! $request->hasHeader('X-Inertia-Partial-Data')
            && $request->header('X-DogLive-Background') !== '1'
            && ! $request->prefetch()
            && ! str_contains(strtolower((string) $request->header('Sec-Purpose')), 'prefetch');
    }

    /**
     * @param  JournalState  $state
     * @param  array<int, string>  $newlyCompleted
     * @return array{choice:?Candidate,local:bool}
     */
    private function selectHint(Request $request, string $route, array $state, array $newlyCompleted): array
    {
        $chapters = QuestCatalog::chapters();
        $selected = $state['selected'];
        if ($selected !== null && isset($chapters[$selected])) {
            $chapters = [$selected => $chapters[$selected]] + $chapters;
        }
        $hidden = array_flip([...$state['completed'], ...$state['skipped']]);
        $visit = null;
        $directStep = $request->query('quest');
        $skippedAdoption = in_array('adopt-dog', $state['skipped'], true);
        $local = null;
        $next = null;
        foreach ($chapters as $id => $chapter) {
            $firstPending = null;
            $onChapterPage = false;
            foreach ($chapter['steps'] as $stepId => $step) {
                $onPage = in_array($route, $step['pages'], true);
                $onChapterPage = $onChapterPage || $onPage;
                if ($step['event'] === 'view:'.$route && in_array($stepId, $newlyCompleted, true)) {
                    $visit = [
                        'stepId' => $stepId, 'chapterId' => $id, 'chapterTitle' => $this->text($chapter['title']),
                        'title' => $this->text($step['title']), 'hint' => $this->text($step['hint']),
                        'url' => $request->getPathInfo(), 'anchor' => null,
                    ];
                }
                if (isset($hidden[$stepId]) || ($skippedAdoption && $step['requiresDog'] && $directStep !== $stepId)) {
                    continue;
                }
                $candidate = ['chapterId' => $id, 'chapterTitle' => $chapter['title'], 'stepId' => $stepId, 'step' => $step];
                $firstPending ??= $candidate;
                if ($onPage) {
                    if ($directStep === $stepId) {
                        $local = $candidate;
                        break 2;
                    }
                    $local ??= $candidate;
                }
            }
            if ($onChapterPage) {
                $next ??= $firstPending;
            }
        }
        // Keep the explanation on the first visit to a read-only section. A normal
        // shared prop survives partial polls and is cleared on the next page visit.
        if ($local === null && $visit !== null) {
            $request->attributes->set('onboardingVisit', $visit);
        }

        return ['choice' => $local ?? $next, 'local' => $local !== null];
    }

    private function ownPage(User $user, Request $request): bool
    {
        $player = $request->route('user');
        $pet = $request->route('pet');

        return (! $player instanceof User || $player->is($user))
            && (! $pet instanceof Pet || $pet->user_id === $user->id);
    }

    private function activeDogId(User $user): ?int
    {
        return $user->pets()->active()->orderBy('id')->value('id');
    }

    /**
     * @param  QuestStep  $step
     * @return array{title: string, hint: string, url: string, anchor: ?string}
     */
    private function step(User $user, array $step, ?int $dogId): array
    {
        $destination = $step['route'];
        $params = [];
        $anchor = $step['anchor'];
        $hint = $this->text($step['hint']);
        if ($dogId === null && $step['requiresDog']) {
            $destination = 'kennel.index';
            $anchor = null;
            $hint = $this->text('First bring a dog home from the kennel.').' '.$hint;
        } elseif (str_starts_with($destination, 'players.')) {
            $params = ['user' => $user->username];
        } elseif ($destination === 'pets.pedigree') {
            $params = ['pet' => $dogId];
        }

        return [
            'title' => $this->text($step['title']), 'hint' => $hint,
            'url' => route($destination, $params, false), 'anchor' => $anchor,
        ];
    }

    private function text(string $key): string
    {
        $translations = Lang::get('onboarding', [], app()->getLocale(), false);

        return is_array($translations) && isset($translations[$key]) ? $translations[$key] : $key;
    }
}
