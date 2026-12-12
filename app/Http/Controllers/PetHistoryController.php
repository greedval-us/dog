<?php

namespace App\Http\Controllers;

use App\Http\PageCursor;
use App\Models\Pet;
use App\Models\User;
use App\Modules\Pets\Calculators\PetHistoryRules;
use App\Modules\Pets\Queries\GetPetHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PetHistoryController extends Controller
{
    public function index(Request $request, Pet $pet, GetPetHistory $history): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $pet->user_id === $user->id, 404);
        $input = $request->validate([
            'kind' => ['sometimes', Rule::in(['action', 'thought'])],
            'period' => ['sometimes', 'integer', Rule::in(PetHistoryRules::PERIODS)],
            'event' => ['nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_.]*$/'],
            'cursor' => ['nullable', 'string', 'max:2048'],
        ]);
        $cursor = PageCursor::chronological($input['cursor'] ?? null, 'occurred_at');

        return response()->json($history->handle(
            $user, $pet->id, app()->getLocale(), $input['kind'] ?? 'action',
            (int) ($input['period'] ?? PetHistoryRules::DEFAULT_DAYS), $input['event'] ?? null, $cursor,
        ));
    }
}
