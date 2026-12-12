<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Players\Queries\GetPlayerAchievements;
use App\Modules\Players\Services\PlayerProgress;
use Inertia\Inertia;
use Inertia\Response;

class PlayerAchievementController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(User $user, GetPlayerAchievements $achievements, PlayerProgress $progress): Response
    {
        $progress->refreshAchievements($user);
        $items = $achievements->handle($user, app()->getLocale());

        return Inertia::render('players/Achievements', [
            'player' => ['username' => $user->username, 'avatarVersion' => $user->avatarVersion()],
            'achievements' => $items,
            'unlockedCount' => count(array_filter($items, static fn (array $achievement): bool => $achievement['unlockedAt'] !== null)),
            'totalCount' => count($items),
        ]);
    }
}
