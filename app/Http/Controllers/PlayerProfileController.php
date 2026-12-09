<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Players\Queries\GetDailyWork;
use App\Modules\Players\Queries\GetPlayerDogs;
use App\Modules\Players\Queries\GetPlayerProfile;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PlayerProfileController extends Controller
{
    public function __invoke(Request $request, User $user, GetPlayerProfile $profile, GetPlayerDogs $dogs, GetDailyWork $work): Response
    {
        $isOwner = $request->user()->is($user);

        return Inertia::render('PlayerProfile', [
            'player' => fn () => $profile->handle($user)->toArray(),
            'dogs' => fn () => $dogs->handle($user, app()->getLocale()),
            'isOwner' => $isOwner,
            'dailyWork' => fn () => $isOwner ? $work->handle($user, app()->getLocale()) : null,
            'inventoryCount' => fn () => $isOwner ? $user->inventoryItems()->count() : null,
            'avatarLimits' => $isOwner ? config('doglive.avatar') : null,
        ]);
    }
}
