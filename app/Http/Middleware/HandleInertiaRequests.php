<?php

namespace App\Http\Middleware;

use App\Http\QuestGuide;
use App\Models\User;
use App\Modules\Pets\Calculators\SkillRules;
use App\Modules\Players\Queries\GetUnreadSystemNotificationCount;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    public function __construct(private GetUnreadSystemNotificationCount $unreadNotifications, private QuestGuide $guide) {}

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => app()->getLocale(),
            'locales' => config('localization.supported'),
            'eventTimezone' => config('game-events.timezone'),
            'maxSkillLevel' => SkillRules::MAX_LEVEL,
            'onboarding' => Inertia::always(fn (): array => [
                'hint' => $user instanceof User ? $this->guide->contextualHint($user, $request) : null,
                'enabled' => $user instanceof User && ($user->onboarding_journal['enabled'] ?? false),
            ]),
            'onboardingVisit' => fn () => $request->attributes->get('onboardingVisit'),
            'systemNotificationUnreadCount' => fn (): int => $user instanceof User
                ? $this->unreadNotifications->handle($user)
                : 0,
            'auth' => fn (): array => [
                'user' => $user instanceof User ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at?->toISOString(),
                    'coins' => $user->coins,
                    'gems' => $user->gems,
                    'avatarVersion' => $user->avatarVersion(),
                ] : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
