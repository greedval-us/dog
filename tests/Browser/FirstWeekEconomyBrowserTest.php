<?php

use App\Models\CurrencyTransaction;
use App\Models\Item;
use App\Models\PetCareAction;
use App\Models\Training;
use App\Models\User;
use App\Models\WorkShift;
use App\Modules\Pets\Services\Events\GameEventMaintenance;
use Carbon\CarbonInterface;
use Database\Seeders\CharacterTraitSeeder;
use Database\Seeders\DiseaseSeeder;
use Database\Seeders\DogSeeder;
use Database\Seeders\PetHistorySeeder;
use Database\Seeders\ShopItemSeeder;
use Database\Seeders\TrainingSeeder;
use Database\Seeders\WorkTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Vite;

test('daily work supports a new player and their dog through the first week', function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    $this->seed([
        DogSeeder::class, CharacterTraitSeeder::class, ShopItemSeeder::class, TrainingSeeder::class,
        DiseaseSeeder::class, PetHistorySeeder::class, WorkTypeSeeder::class,
    ]);
    $firstMorning = now(config('doglive.work_timezone'))->toImmutable()->startOfDay()->addHours(9);
    $this->travelTo($firstMorning);

    /** Simulate a healthy scheduler across time jumps so care requests do not catch up a week of events. */
    Cache::forever(GameEventMaintenance::RECENT_RUN_KEY, true);

    $username = 'first_week_player';
    $page = visit(route('register', absolute: false), ['viewport' => ['width' => 1440, 'height' => 900]]);
    $page->click('.language-switcher button[lang="en"]')
        ->assertAttribute('.language-switcher button[lang="en"]', 'aria-pressed', 'true')
        ->fill('#name', 'First Week Player')
        ->fill('#username', $username)
        ->fill('#email', 'first-week-player@example.test')
        ->fill('#password', 'DogLive-FirstWeek-91!')
        ->fill('#password_confirmation', 'DogLive-FirstWeek-91!')
        ->click('[data-test="register-user-button"]')
        ->assertPresent('.wallet [title="Coins: 300"]')
        ->click('role=link[name="Visit the kennel"]')
        ->assertPathIs('/kennel')
        ->click('.breed-choice:has(input[aria-label="German Shepherd"])')
        ->fill('#pet-name', 'Sunny')
        ->press('Take home for free')
        ->assertSeeIn('.pet-hero h1', 'Sunny');

    $owner = User::query()->where('username', $username)->sole();
    $pet = $owner->pets()->sole();
    $foodId = Item::query()->where('code', 'daily_kibble')->valueOrFail('id');
    $precision = Training::query()->where('code', 'precision')->sole();
    $dashboard = route('dashboard', ['pet' => $pet->id], absolute: false);
    $profile = route('players.show', ['user' => $username], absolute: false);

    $buy = function (string $category, string $product, int $price) use ($page, $owner): void {
        $newBalance = $owner->fresh()->coins - $price;
        $page->navigate(route('shop.index', absolute: false))
            ->click('.shop-category:has-text("'.$category.'")')
            ->click('.shop-item[aria-label="View '.$product.'"]')
            ->assertSeeIn('.shop-price-row', $price.' coins')
            ->press('Buy item')
            ->assertPresent('.wallet [title="Coins: '.$newBalance.'"]');
    };
    foreach ([
        ['Food', 'Everyday kibble', 35],
        ['Collars', 'Everyday collar', 50],
        ['Leashes', 'Walking leash', 55],
        ['Sports equipment', 'Training cones', 60],
    ] as [$category, $product, $price]) {
        $buy($category, $product, $price);
    }
    $page->assertPresent('.wallet [title="Coins: 100"]');

    $openDashboard = function () use ($page, $dashboard): void {
        $page->navigate($dashboard);
        /** Match the frozen server clock even when a request takes longer than a care action. */
        $page->script('window.careClock = performance.now(); performance.now = () => window.careClock');
        $page->assertSeeIn('.pet-hero h1', 'Sunny');
    };
    $advanceClock = function (CarbonInterface $time) use ($page): void {
        $milliseconds = ($time->getTimestamp() - now()->getTimestamp()) * 1000;
        $this->travelTo($time);
        $page->script("window.careClock += {$milliseconds}");
    };
    $finish = function (string $variant) use ($page, $pet, $advanceClock): void {
        $page->assertPresent('#pet-care .pet-care-progress');
        $action = PetCareAction::query()->where('pet_id', $pet->id)->where('variant', $variant)->latest('id')->firstOrFail();
        expect($action->completed_at)->toBeNull();
        $advanceClock($action->ends_at);
        $page->page()->locator('#pet-care .pet-care-progress')->waitFor(['state' => 'detached', 'timeout' => 15_000]);
        expect($action->fresh()->completed_at)->toEqual($action->ends_at);
        $advanceClock($action->available_at);
    };
    $care = function (string $button, string $variant, int $seconds) use ($page, $finish): void {
        $page->keys('#pet-care button[aria-label="'.$button.'"]', 'Enter')
            ->click('[role="dialog"] input[value="'.$variant.'"]')
            ->assertButtonEnabled('Start · '.$seconds.' sec')
            ->press('Start · '.$seconds.' sec');
        $finish($variant);
    };
    $readState = function (string $label) use ($page): float {
        $value = $page->attribute('progress[aria-label="'.$label.'"]', 'aria-valuetext');
        expect($value)->not->toBeNull($label);

        return (float) $value;
    };
    $replenish = function (string $state, int $target, string $variant) use ($readState, $owner, $foodId, $openDashboard, $buy, $care): void {
        for ($attempt = 0; $attempt < 5 && $readState($state) < $target; $attempt++) {
            if ($variant === 'meal' && ! $owner->inventoryItems()->where('item_id', $foodId)->where('remaining_uses', '>', 0)->exists()) {
                $buy('Food', 'Everyday kibble', 35);
                $openDashboard();
            }
            $care('Feed', $variant, 5);
        }
        expect($readState($state))->toBeGreaterThanOrEqual($target);
    };

    for ($day = 0; $day < 7; $day++) {
        $morning = $firstMorning->addDays($day);
        if ($day > 0) {
            $this->travelTo($morning);
        }
        $balanceAfterShift = $owner->fresh()->coins + 50;
        $page->navigate($profile)
            ->assertSeeIn('.player-work-job', '50 coins')
            ->press('Go to work')
            ->assertSeeIn('.player-work-complete', '50 coins')
            ->assertPresent('.wallet [title="Coins: '.$balanceAfterShift.'"]');
        $openDashboard();

        if ($readState('Energy') < 35) {
            $care('Sleep', 'nap', 10);
        }
        $replenish('Satiety', 70, 'meal');
        $replenish('Hydration', 70, 'water');
        $care('Walk', 'walk', 15);
        $page->click('role=tab[name="Development"]')
            ->click('#pet-training button:has-text("Precision exercises")')
            ->press('Start · 5 sec');
        $finish('training:'.$precision->id);
        $replenish('Satiety', 90, 'meal');
        $replenish('Hydration', 95, 'water');

        $this->travelTo($morning->addHours(12));
        $openDashboard();
        $replenish('Satiety', 90, 'meal');
        $replenish('Hydration', 95, 'water');
        expect($readState('Health'))->toBeGreaterThanOrEqual(90);
    }

    $shifts = WorkShift::query()->whereBelongsTo($owner)->orderBy('worked_on')->get();
    expect($shifts->pluck('coins_reward')->all())->toBe(array_fill(0, 7, 50))
        ->and($shifts->pluck('gems_reward')->all())->toBe([0, 0, 0, 0, 5, 0, 0]);
    expect(PetCareAction::query()->where('pet_id', $pet->id)->whereNotNull('completed_at')->where('variant', 'walk')->count())->toBe(7)
        ->and(PetCareAction::query()->where('pet_id', $pet->id)->whereNotNull('completed_at')->where('variant', 'training:'.$precision->id)->count())->toBe(7);

    $foodPacks = $owner->itemPurchases()->where('item_id', $foodId)->count();
    $ledger = CurrencyTransaction::query()->whereBelongsTo($owner)->where('currency', 'coins');
    expect((int) (clone $ledger)->where('reason', 'registration_bonus')->sum('amount'))->toBe(300)
        ->and((int) (clone $ledger)->where('reason', 'daily_work')->sum('amount'))->toBe(350)
        ->and((int) (clone $ledger)->where('reason', 'item_purchase')->sum('amount'))->toBe(-165 - 35 * $foodPacks);
    $meals = PetCareAction::query()->where('pet_id', $pet->id)->whereNotNull('completed_at')->where('variant', 'meal')->count();
    $suppliesUsed = $meals * (35 / 5) + 7 * (50 / 25 + 55 / 25 + 60 / 20);
    expect($suppliesUsed)->toBeLessThanOrEqual(350);
    $balance = 650 - 165 - 35 * $foodPacks;
    expect($balance)->toBeGreaterThan(0);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => $balance, 'gems' => 5, 'pet_slots' => 1]);

    $page->refresh()
        ->assertPresent('.wallet [title="Coins: '.$balance.'"]')
        ->click('button[aria-label="Unlock slot 2"]')
        ->assertSeeIn('.pet-slot-dialog', '100 coins')
        ->screenshot(fullPage: false, filename: 'first-week-balance-and-slot')
        ->click('.pet-slot-dialog button:text-is("Cancel")')
        ->click('.doglive-sidebar a[aria-label="Kennel"]')
        ->assertSeeIn('.kennel-heading', 'A new friend for 500 coins')
        ->assertPresent('.wallet [title="Coins: '.$balance.'"]')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: 'first-week-second-dog-price');
});
