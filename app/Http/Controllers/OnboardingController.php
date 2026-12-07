<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Modules\Onboarding\QuestGuide;
use App\Modules\Onboarding\QuestJournal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    public function index(Request $request, QuestGuide $guide): Response
    {
        return Inertia::render('Onboarding', ['journal' => $guide->page($this->player($request))]);
    }

    public function hints(Request $request, QuestJournal $journal): RedirectResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $journal->setHints($this->player($request), $request->boolean('enabled'));

        return back();
    }

    public function skip(Request $request, string $step, QuestJournal $journal): RedirectResponse
    {
        $journal->skip($this->player($request), $step);

        return back();
    }

    public function resume(Request $request, string $step, QuestJournal $journal): RedirectResponse
    {
        $journal->resume($this->player($request), $step);

        return back();
    }

    public function select(Request $request, string $chapter, QuestJournal $journal): RedirectResponse
    {
        $journal->select($this->player($request), $chapter);

        return back();
    }

    private function player(Request $request): User
    {
        $player = $request->user();
        abort_unless($player instanceof User, 403);

        return $player;
    }
}
