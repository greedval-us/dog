<?php

namespace App\Http\Middleware;

use App\Jobs\RecoverGameEvents;
use App\Models\User;
use App\Modules\Pets\Actions\RecordPetOwnerActivity;
use App\Modules\Pets\Enums\PetBoardingPlan;
use App\Modules\Pets\Exceptions\PendingGameEventRegistration;
use App\Modules\Pets\Services\Events\GameEventMaintenance;
use App\Modules\Pets\Services\GameEventProcessor;
use App\Modules\Pets\Services\PetLifecycle;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

use function Illuminate\Support\defer;

class SynchronizePetLifecycle
{
    public function __construct(
        private PetLifecycle $lifecycle,
        private GameEventProcessor $events,
        private RecordPetOwnerActivity $activity,
        private GameEventMaintenance $maintenance,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $at = CarbonImmutable::now()->startOfSecond();
        $actionSynchronizesOwner = $this->actionSynchronizesOwner($request);
        $actorSynchronized = false;
        $interactive = $this->isInteractive($request);
        $gamePoll = $request->header('X-DogLive-Background') === '1' && $request->routeIs('game-events.*', 'dashboard');
        if ($actor instanceof User && ($interactive || $gamePoll)) {
            $this->requestEventRecovery();
        }
        if ($actor instanceof User && $interactive) {
            $this->activity->handle($actor, $at);
            $actor->refresh();
            if (! $actionSynchronizesOwner && $actor->boarding_plan !== PetBoardingPlan::Off) {
                try {
                    $this->lifecycle->synchronizeOwner($actor, $at);
                    $actor->refresh();
                    $actorSynchronized = true;
                } catch (PendingGameEventRegistration) {
                    // The normal event gate below owns processing and temporary HTTP refusals.
                }
            }
        }
        $user = $actor;
        if ($request->routeIs('players.show', 'players.achievements', 'players.memorial.*')) {
            $user = $request->route('user');
        }
        if (! $user instanceof User || ! $request->routeIs(
            'dashboard', 'game-events.*', 'breeding.*', 'puppies.*', 'dog-work.*', 'veterinarian.*', 'pet-market.*',
            'pets.care.*', 'pets.skills.*', 'pets.retire', 'pets.thoughts.*', 'pets.appearance.*',
            'pets.history.*', 'pet-slots.*', 'kennel.*', 'care-items',
            'players.show', 'players.achievements', 'players.memorial.*',
        )) {
            return $next($request);
        }
        if ($request->isMethodSafe() && $request->hasHeader('X-Inertia-Partial-Data')
            && (($request->routeIs('game-events.show') && $request->header('X-Inertia-Partial-Component') === 'GameEventShow')
                || ($request->routeIs('game-events.index') && $request->header('X-Inertia-Partial-Component') === 'GameEvents'))) {
            return $next($request);
        }
        $limit = (int) config('game-events.processing.http_batch_size', 0);
        if ($limit > 0) {
            $this->events->processDue($at, $user, $limit);
        }
        if ($this->events->hasDueRegistrations($user, $at)) {
            if (! $request->isMethodSafe() && $request->hasHeader('X-Inertia')) {
                Inertia::flash('toast', ['type' => 'error', 'message' => __('events.errors.processing')]);

                return redirect()->back(303)->withErrors(['event' => __('events.errors.processing')]);
            }
            abort_unless($request->isMethodSafe(), 503, __('events.errors.processing'), ['Retry-After' => '60']);

            return $next($request);
        }
        if (! $actionSynchronizesOwner && ! ($actorSynchronized && $actor instanceof User && $actor->id === $user->id)) {
            $this->lifecycle->synchronizeOwner($user, $at);
        }

        return $next($request);
    }

    private function requestEventRecovery(): void
    {
        rescue(function (): void {
            if (! GameEventMaintenance::needsRecovery()) {
                return;
            }

            if (GameEventMaintenance::recoveryOverdue()) {
                defer(fn () => $this->maintenance->recover(limit: 1), 'game-events:recovery')->always();

                return;
            }

            $driver = config('queue.connections.'.config('queue.default').'.driver');
            if (in_array($driver, ['redis', 'database', 'sqs', 'beanstalkd'], true)) {
                RecoverGameEvents::dispatch();
            }
        });
    }

    private function actionSynchronizesOwner(Request $request): bool
    {
        // These Actions settle the actor's lifecycle before their gameplay transaction.
        // Multi-owner Actions can hit another owner's event guard before settling the actor.
        return $request->routeIs(
            'game-events.register', 'breeding.listings.store', 'puppies.keep',
            'dog-work.store', 'dog-work.complete', 'veterinarian.store',
            'pets.care.store', 'pets.care.complete', 'pets.skills.store', 'pets.retire', 'pets.sale.store', 'pets.surrender',
            'pets.thoughts.store', 'pets.appearance.update', 'pets.appearance.purchase', 'kennel.store', 'kennel.purchase',
        );
    }

    private function isInteractive(Request $request): bool
    {
        if ($request->isMethod('HEAD') || $request->header('X-DogLive-Background') === '1'
            || $request->routeIs('notifications.*', 'players.avatar.show', 'assets.image', 'breeds.image', 'pet-scene',
                'care-items')) {
            return false;
        }

        return ! str_contains(strtolower($request->header('Purpose', '').' '.$request->header('Sec-Purpose', '')), 'prefetch');
    }
}
