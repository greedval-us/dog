<?php

namespace App\Http\Controllers;

use App\Models\Pet;
use App\Models\User;
use App\Modules\Players\Queries\GetPetMemorial;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PetMemorialController extends Controller
{
    public function index(Request $request, User $user, GetPetMemorial $memorial): Response
    {
        $request->validate(['cursor' => ['nullable', 'string', 'max:1000']]);

        return Inertia::render('PetMemorial', [
            'player' => fn () => ['username' => $user->username, 'dogsCount' => $user->pets()->active()->count()],
            'isOwner' => $request->user()->is($user),
            'pets' => $memorial->handle($user, app()->getLocale()),
        ]);
    }

    public function show(Request $request, User $user, Pet $pet, GetPetMemorial $memorial): Response
    {
        $snapshot = $memorial->pet($user, $pet->id, app()->getLocale());

        return Inertia::render('PetMemorialShow', [
            'player' => ['username' => $user->username],
            'isOwner' => $request->user()->is($user),
            'pet' => $snapshot['pet']->toArray(),
            'appearance' => $snapshot['appearance']->toArray(),
            'learnedSkills' => $snapshot['learnedSkills'],
        ]);
    }
}
