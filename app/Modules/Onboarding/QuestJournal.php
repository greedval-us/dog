<?php

namespace App\Modules\Onboarding;

use App\Models\User;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Players\Services\PlayerNotifications;
use App\Modules\Players\Services\PlayerWallet;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** @phpstan-type JournalState array{enabled:bool,selected:?string,completed:list<string>,skipped:list<string>,earned:list<string>} */
final class QuestJournal implements RecordQuestEvent
{
    public function __construct(private PlayerWallet $wallet, private PlayerNotifications $notifications) {}

    /** @return JournalState */
    public static function initialState(bool $enabled = true): array
    {
        return ['enabled' => $enabled, 'selected' => null, 'completed' => [], 'skipped' => [], 'earned' => []];
    }

    /** @return JournalState */
    public function journal(User $user): array
    {
        return $user->onboarding_journal ?? self::initialState(false);
    }

    public function setHints(User $user, bool $enabled): void
    {
        $this->change($user, function (array $state, User $owner) use ($enabled): array {
            if ($owner->onboarding_journal === null && ($owner->starter_pet_claimed_at !== null || $owner->pets()->exists())) {
                $state['completed'][] = 'adopt-dog';
                if ($owner->starter_pet_claimed_at !== null) {
                    $state['completed'][] = 'visit-kennel';
                }
            }
            $state['enabled'] = $enabled;

            if ($enabled && $owner->pet_slots > 1) {
                return $this->completeSteps($owner, $state, ['unlock-slot']);
            }

            return $state;
        }, enroll: $enabled);
    }

    public function reconcileUnlockedSlot(User $user): void
    {
        $state = $user->onboarding_journal;
        if ($state !== null && $user->pet_slots > 1 && ! in_array('unlock-slot', $state['completed'], true)) {
            $this->record($user, 'slot.unlocked');
        }
    }

    public function select(User $user, string $chapter): void
    {
        if (! isset(QuestCatalog::chapters()[$chapter])) {
            throw ValidationException::withMessages(['chapter' => __('validation.in', ['attribute' => 'chapter'])]);
        }

        $this->change($user, function (array $state) use ($chapter): array {
            $state['selected'] = $chapter;

            return $state;
        });
    }

    public function skip(User $user, string $step): void
    {
        $this->assertKnownStep($step);
        $this->change($user, function (array $state) use ($step): array {
            if (! in_array($step, $state['completed'], true) && ! in_array($step, $state['skipped'], true)) {
                $state['skipped'][] = $step;
            }

            return $state;
        });
    }

    public function resume(User $user, string $step): void
    {
        $this->assertKnownStep($step);
        $this->change($user, function (array $state) use ($step): array {
            $state['skipped'] = array_values(array_diff($state['skipped'], [$step]));

            return $state;
        });
    }

    public function record(User $user, string $event): void
    {
        if (array_key_exists('onboarding_journal', $user->getAttributes()) && $user->onboarding_journal === null) {
            return;
        }
        $chapters = QuestCatalog::chapters();
        $steps = [];
        foreach ($chapters as $chapter) {
            foreach ($chapter['steps'] as $id => $step) {
                if ($step['event'] === $event) {
                    $steps[] = $id;
                }
            }
        }
        if ($steps === []) {
            return;
        }

        $this->change($user, fn (array $state, User $owner): array => $this->completeSteps($owner, $state, $steps), pending: $steps);
    }

    /**
     * @param  JournalState  $state
     * @param  list<string>  $steps
     * @return JournalState
     */
    private function completeSteps(User $owner, array $state, array $steps): array
    {
        $state['completed'] = array_values(array_unique([...$state['completed'], ...$steps]));
        $state['skipped'] = array_values(array_diff($state['skipped'], $steps));
        foreach (QuestCatalog::chapters() as $id => $chapter) {
            if (in_array($id, $state['earned'], true) || array_diff(array_keys($chapter['steps']), $state['completed']) !== []) {
                continue;
            }

            $entry = $this->wallet->change($owner, 'coins', $chapter['coins'], 'onboarding:'.$id, 'onboarding_chapter');
            $owner->coins = $entry->balance_after;
            $owner->syncOriginalAttribute('coins');
            $state['earned'][] = $id;
            $this->notifications->questChapterCompleted($owner, $chapter['title'], $chapter['badge'], $chapter['coins']);
        }

        return $state;
    }

    private function assertKnownStep(string $step): void
    {
        foreach (QuestCatalog::chapters() as $chapter) {
            if (isset($chapter['steps'][$step])) {
                return;
            }
        }
        throw ValidationException::withMessages(['step' => __('validation.in', ['attribute' => 'step'])]);
    }

    /**
     * The wallet locks the same player row. Holding it here serializes hints, skips, real actions and rewards.
     * The pending predicate avoids locking legacy accounts or rewriting completed steps on repeated visits.
     *
     * @param  Closure(JournalState, User): JournalState  $apply
     * @param  list<string>  $pending
     */
    private function change(User $user, Closure $apply, bool $enroll = false, array $pending = []): void
    {
        DB::transaction(function () use ($user, $apply, $enroll, $pending): void {
            $query = User::query()->whereKey($user->id);
            if (! $enroll) {
                $query->whereNotNull('onboarding_journal');
            }
            if ($pending !== []) {
                $query->where(function (Builder $query) use ($pending): void {
                    foreach ($pending as $step) {
                        $query->orWhereJsonDoesntContain('onboarding_journal->completed', $step);
                    }
                });
            }
            $owner = $query->lockForUpdate()->first(['id', 'onboarding_journal', 'coins', 'starter_pet_claimed_at', 'pet_slots']);
            if ($owner === null) {
                return;
            }

            $state = $apply($owner->onboarding_journal ?? self::initialState(), $owner);
            if ($state !== $owner->onboarding_journal) {
                $owner->onboarding_journal = $state;
                $owner->save();
            }

            DB::afterCommit(fn () => $this->syncPlayer($user, $owner));
        }, attempts: 3);
    }

    private function syncPlayer(User $user, User $owner): void
    {
        $user->onboarding_journal = $owner->onboarding_journal;
        $user->coins = $owner->coins;
        $user->syncOriginalAttributes(['onboarding_journal', 'coins']);
    }
}
