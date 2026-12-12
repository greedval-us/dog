<?php

namespace App\Http\Controllers;

use App\Http\PageCursor;
use App\Models\User;
use App\Modules\Appearance\Queries\GetPetAppearance;
use App\Modules\Pets\Queries\GetPetCare;
use App\Modules\Pets\Queries\GetPetCareer;
use App\Modules\Pets\Queries\GetPetOwnership;
use App\Modules\Pets\Queries\GetPetSkills;
use App\Modules\Pets\Queries\GetPetSlots;
use App\Modules\Pets\Queries\GetPrimaryPet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, GetPrimaryPet $getPrimaryPet, GetPetAppearance $getAppearance, GetPetSlots $getSlots, GetPetCare $getCare, GetPetSkills $getSkills, GetPetCareer $getCareer, GetPetOwnership $getOwnership): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $input = $request->validate([
            'pet' => ['sometimes', 'integer', 'min:1'],
            'career_cursor' => ['nullable', 'string', 'max:2048'],
        ]);
        $cursor = PageCursor::chronological($input['career_cursor'] ?? null, 'completed_at');
        $selectedPet = $request->has('pet')
            ? $user->pets()->whereKey($request->integer('pet'))->firstOrFail()
            : $user->pets()->active()->oldest('id')->first();
        $petId = $selectedPet?->id;

        if ($selectedPet !== null && ! $selectedPet->isActive()) {
            if ($selectedPet->surrendered_at !== null) {
                return to_route('dashboard');
            }

            return to_route('players.memorial.show', ['user' => $user->username, 'pet' => $petId]);
        }

        return Inertia::render('Dashboard', [
            'dashboardSelection' => ['petId' => $petId, 'url' => $request->getRequestUri()],
            'dashboardPetId' => Inertia::always($petId),
            'canClaimStarterPet' => fn () => $user->canClaimStarterPet(),
            'slots' => fn () => $getSlots->handle($user),
            'pet' => fn () => $petId === null ? null : $getPrimaryPet->handle($user, app()->getLocale(), $petId)?->toArray(),
            'ownership' => fn () => $petId === null ? null : $getOwnership->handle($user, $petId, app()->getLocale()),
            'career' => Inertia::optional(function () use ($petId, $user, $getCareer, $cursor): ?array {
                if ($petId === null) {
                    return null;
                }

                return $getCareer->handle($user, $petId, app()->getLocale(), $cursor);
            }),
            'careerResults' => Inertia::optional(fn () => $petId === null ? null : $getCareer->results($user, $petId, app()->getLocale(), $cursor)),
            'care' => Inertia::defer(fn () => $petId === null ? null : $getCare->handle($user, $petId, app()->getLocale()), 'care', rescue: true),
            'skills' => Inertia::defer(fn () => $petId === null ? null : $getSkills->handle($user, $petId, app()->getLocale()), 'care', rescue: true),
            'appearance' => Inertia::defer(fn () => $petId === null ? null : $getAppearance->handle($user, $petId, app()->getLocale())->toArray(), 'appearance', rescue: true),
        ]);
    }
}
