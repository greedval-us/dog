<?php

use App\Models\CurrencyTransaction;
use App\Models\Dog;
use App\Models\InventoryItem;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\KennelPurchase;
use App\Models\Pet;
use App\Models\PetCareAction;
use App\Models\PetHistoryEvent;
use App\Models\Training;
use App\Models\User;
use Database\Seeders\CharacterTraitSeeder;
use Database\Seeders\DogSeeder;
use Database\Seeders\PetHistorySeeder;
use Database\Seeders\ShopItemSeeder;
use Database\Seeders\TrainingSeeder;
use Database\Seeders\WorkTypeSeeder;
use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    $this->freezeSecond();
});

test('a new player can buy starter supplies, care for the dog and earn the daily wage', function () {
    $this->seed([DogSeeder::class, CharacterTraitSeeder::class, ShopItemSeeder::class, TrainingSeeder::class, PetHistorySeeder::class, WorkTypeSeeder::class]);
    $username = 'new_player_budget';
    $page = visit(route('register', absolute: false), ['viewport' => ['width' => 1440, 'height' => 900]]);
    $page->click('.language-switcher button[lang="en"]')
        ->assertAttribute('.language-switcher button[lang="en"]', 'aria-pressed', 'true')
        ->fill('#name', 'New Player')
        ->fill('#username', $username)
        ->fill('#email', 'new-player-budget@example.test')
        ->fill('#password', 'DogLive-Starter-91!')
        ->fill('#password_confirmation', 'DogLive-Starter-91!')
        ->click('[data-test="register-user-button"]')
        ->assertSeeIn('.topbar-greeting strong', $username)
        ->assertPresent('.wallet [title="Coins: 300"]')
        ->click('role=link[name="Visit the kennel"]')
        ->assertPathIs('/kennel')
        ->click('.breed-choice:has(input[aria-label="German Shepherd"])')
        ->fill('#pet-name', 'Sunny')
        ->press('Take home for free')
        ->assertSeeIn('.pet-hero h1', 'Sunny')
        ->assertPresent('.wallet [title="Coins: 300"]')
        ->click('.doglive-sidebar a[aria-label="Shop"]');

    $owner = User::query()->where('username', $username)->sole();
    $pet = $owner->pets()->sole();
    foreach ([
        ['Food', 'Everyday kibble', 35, 265],
        ['Collars', 'Everyday collar', 50, 215],
        ['Leashes', 'Walking leash', 55, 160],
        ['Sports equipment', 'Training cones', 60, 100],
    ] as $index => [$category, $name, $price, $balance]) {
        $page->click('.shop-category:has-text("'.$category.'")')
            ->click('.shop-item[aria-label="View '.$name.'"]')
            ->assertSeeIn('.shop-price-row', $price.' coins')
            ->press('Buy item')
            ->assertSeeIn('.shop-heading-actions', 'Items in inventory: '.($index + 1))
            ->assertPresent('.wallet [title="Coins: '.$balance.'"]');
    }

    $page->screenshot(fullPage: false, filename: 'new-player-budget-shop');
    $completeActivity = function (string $variant, string $label) use ($page, $pet): PetCareAction {
        $page->assertSeeIn('.pet-care-progress', $label);
        $action = PetCareAction::query()->where('pet_id', $pet->id)->where('variant', $variant)->sole();
        $milliseconds = ($action->ends_at->getTimestamp() - now()->getTimestamp()) * 1000;
        $this->travelTo($action->ends_at);
        $page->script("performance.now = ((original) => () => original() + {$milliseconds})(performance.now.bind(performance))");
        $page->assertMissing('.pet-care-progress')
            ->assertPresent('.wallet [title="Coins: 100"]');

        return $action;
    };

    $page->click('.doglive-sidebar a[aria-label="My dog"]')
        ->assertSeeIn('.pet-hero h1', 'Sunny')
        ->keys('#pet-care button[aria-label="Walk"]', 'Enter')
        ->click('[role="dialog"] input[value="walk"]')
        ->assertPresent('.pet-care-item-value strong:text-is("Everyday collar")')
        ->assertPresent('.pet-care-item-value strong:text-is("Walking leash")')
        ->press('Start · 15 sec');
    $walk = $completeActivity('walk', 'Walk outside');

    $page->keys('#pet-care button[aria-label="Feed"]', 'Enter')
        ->click('[role="dialog"] input[value="meal"]')
        ->assertSeeIn('.pet-care-item-value', 'Everyday kibble')
        ->press('Start · 5 sec');
    $meal = $completeActivity('meal', 'A portion of food');

    $page->click('role=tab[name="Development"]')
        ->click('#pet-training button:has-text("Precision exercises")')
        ->assertSeeIn('.pet-care-item-value', 'Training cones')
        ->press('Start · 5 sec');
    $precision = Training::query()->where('code', 'precision')->sole();
    $training = $completeActivity('training:'.$precision->id, 'Precision exercises');

    $page->refresh()
        ->click('role=tab[name="History"]')
        ->assertPresent('.pet-history-entry:has(.pet-history-stage.is-completed):has-text("Precision exercises")')
        ->click('.doglive-sidebar a[aria-label="Player card"]')
        ->assertSeeIn('.player-work-job', 'Shelter helper')
        ->assertSeeIn('.player-work-job', '50 coins')
        ->press('Go to work')
        ->assertSeeIn('.player-work-complete', '50 coins')
        ->assertPresent('.wallet [title="Coins: 150"]')
        ->refresh()
        ->assertSeeIn('.player-work-complete', 'Today’s shift is complete')
        ->assertMissing('.player-work-job')
        ->assertPresent('.wallet [title="Coins: 150"]')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: 'new-player-budget-wage');

    $inventory = $owner->inventoryItems()->with('item:id,code')->get()->keyBy('item.code');
    foreach (['daily_kibble' => 4, 'everyday_collar' => 24, 'walking_leash' => 24, 'training_cones' => 19] as $code => $remaining) {
        expect($inventory[$code]->remaining_uses)->toBe($remaining, $code);
    }
    foreach ([[$walk, 'care.walk'], [$meal, 'care.meal'], [$training, 'training']] as [$action, $event]) {
        $this->assertDatabaseHas('pet_history_entries', [
            'pet_id' => $pet->id, 'event_code' => $event, 'source_key' => 'care:'.$action->id.':completed',
        ]);
    }
    expect($pet->fresh()->obedience)->toBeGreaterThan($pet->obedience);
    $this->assertDatabaseCount('item_usages', 4);
    $this->assertDatabaseHas('work_shifts', ['user_id' => $owner->id, 'coins_reward' => 50, 'streak_day' => 1]);
    $this->assertDatabaseCount('work_shifts', 1);
    $this->assertDatabaseHas('users', ['id' => $owner->id, 'coins' => 150]);

    $ledger = CurrencyTransaction::query()->whereBelongsTo($owner)->where('currency', 'coins')->oldest('id')->get();
    expect($ledger->pluck('amount')->all())->toBe([300, -35, -50, -55, -60, 50])
        ->and($ledger->pluck('balance_after')->all())->toBe([300, 265, 215, 160, 100, 150])
        ->and($ledger->pluck('reason')->all())->toBe(['registration_bonus', 'item_purchase', 'item_purchase', 'item_purchase', 'item_purchase', 'daily_work']);
});

test('a missing supply blocks feeding while fresh water remains available on mobile', function () {
    $owner = User::factory()->create(['locale' => 'en']);
    $pet = Pet::factory()->for($owner)->create([
        'name' => 'Milo', 'satiety' => 20, 'satiety_max' => 100,
        'hydration' => 20, 'hydration_max' => 100,
    ]);
    $this->actingAs($owner->refresh());

    $page = visit(route('dashboard', ['pet' => $pet->id], absolute: false))
        ->on()->mobile()->assertPresent('#pet-care');
    $page->click('button[aria-label="Wellbeing"]')
        ->assertSeeIn('.help-hint-content[aria-label="Wellbeing"]', 'Below 25% — needs care.')
        ->keys('button[aria-label="Wellbeing"]', 'Escape')
        ->assertMissing('.help-hint-content[aria-label="Wellbeing"]');
    $page->keys('button[aria-label="Wellbeing"]', 'Tab')
        ->assertPresent('button:focus')
        ->keys('button:focus', 'Shift+Tab')
        ->assertPresent('button[aria-label="Wellbeing"]:focus')
        ->assertSeeIn('.help-hint-content[aria-label="Wellbeing"]', 'Below 25% — needs care.')
        ->keys('button[aria-label="Wellbeing"]', 'Tab')
        ->assertMissing('.help-hint-content[aria-label="Wellbeing"]')
        ->keys('button:focus', 'Escape')
        ->assertMissing('.help-hint-content');
    $page->click('#pet-care button[aria-label="Feed"]')
        ->assertSeeIn('[role="dialog"]', 'No suitable item in your inventory.')
        ->assertDisabled('[role="dialog"] button[type="submit"]')
        ->assertSeeLink('Go to shop')
        ->click('[role="dialog"] input[value="water"]')
        ->assertSeeIn('[role="dialog"]', 'No items needed')
        ->assertButtonEnabled('Start · 5 sec')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseCount('pet_care_actions', 0);
    $this->assertDatabaseCount('item_usages', 0);
});

test('feeding spends the chosen supply once and the active receipt survives a page reload', function () {
    $owner = User::factory()->create(['locale' => 'en']);
    $pet = Pet::factory()->for($owner)->create(['name' => 'Milo', 'satiety' => 20, 'satiety_max' => 100]);
    $food = Item::factory()->for(ItemCategory::factory()->state(['code' => 'food']), 'category')->create();
    $first = InventoryItem::factory()->for($owner)->for($food)->create([
        'name' => ['en' => 'First food', 'ru' => 'Первый корм'], 'remaining_uses' => 3,
    ]);
    $selected = InventoryItem::factory()->for($owner)->for($food)->create([
        'name' => ['en' => 'Selected food', 'ru' => 'Выбранный корм'], 'remaining_uses' => 4,
    ]);
    $this->actingAs($owner->refresh());
    $dashboard = route('dashboard', ['pet' => $pet->id], absolute: false);

    $page = visit($dashboard);
    $page->click('#pet-care button[aria-label="Feed"]')
        ->assertSelected('.pet-care-supplies select', (string) $first->id)
        ->select('.pet-care-supplies select', (string) $selected->id)
        ->assertSelected('.pet-care-supplies select', (string) $selected->id)
        ->press('Start · 5 sec')
        ->assertMissing('[role="dialog"]')
        ->assertSeeIn('.pet-care-progress', 'A portion of food')
        ->assertPresent('#pet-care progress');

    $receipt = PetCareAction::query()->sole();
    expect($receipt->inventory_item_ids)->toBe(['food' => $selected->id]);
    $page->navigate($dashboard)
        ->assertSeeIn('.pet-care-progress', 'A portion of food')
        ->assertPresent('#pet-care progress')
        ->click('#pet-care button[aria-label="Feed"]')
        ->assertDisabled('[role="dialog"] button[type="submit"]')
        ->assertSeeIn('[role="dialog"]', 'Your dog is busy with another activity.')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('inventory_items', ['id' => $first->id, 'remaining_uses' => 3]);
    $this->assertDatabaseHas('inventory_items', ['id' => $selected->id, 'remaining_uses' => 3]);
    $this->assertDatabaseHas('item_usages', ['inventory_item_id' => $selected->id, 'uses_spent' => 1]);
    $this->assertDatabaseHas('pet_care_actions', ['id' => $receipt->id, 'completed_at' => null]);
    $this->assertDatabaseCount('pet_care_actions', 1);
    $this->assertDatabaseCount('item_usages', 1);
});

test('the care timer applies the result automatically and reloading does not award it again', function (string $locale, int $width, string $colorScheme) {
    config(['pet_states.decay_per_hour.hydration' => 0]);
    $owner = User::factory()->create(['locale' => $locale]);
    $pet = Pet::factory()->for($owner)->create(['name' => 'Milo', 'hydration' => 20, 'hydration_max' => 100]);
    PetHistoryEvent::factory()->create(['code' => 'care.water']);
    $this->actingAs($owner->refresh());
    $dashboard = route('dashboard', ['pet' => $pet->id], absolute: false);

    [$feed, $start, $water, $hydration, $notifications, $completed] = $locale === 'ru'
        ? ['Покормить', 'Начать · 5 сек', 'Свежая вода', 'Запас воды', 'Уведомления', 'Уход завершён. Состояние собаки обновлено.']
        : ['Feed', 'Start · 5 sec', 'Fresh water', 'Hydration', 'Notifications', 'Care completed. Your dog’s condition has been updated.'];
    $toastIsInsideViewport = <<<'JS'
        (() => {
            const toast = document.querySelector('[data-sonner-toast][data-front="true"]');
            if (!toast) return false;
            const bounds = toast.getBoundingClientRect();
            return bounds.width > 0 && bounds.height > 0
                && bounds.top >= 0 && bounds.bottom <= window.innerHeight
                && bounds.left >= 0 && bounds.right <= window.innerWidth;
        })()
        JS;

    $page = visit($dashboard, ['viewport' => ['width' => $width, 'height' => 900], 'colorScheme' => $colorScheme]);
    if ($width === 1440) {
        $page->hover('button[aria-label="Wellbeing"]')
            ->assertSeeIn('.help-hint-content[aria-label="Wellbeing"]', 'Below 25% — needs care.')
            ->click('button[aria-label="Wellbeing"]')
            ->assertSeeIn('.help-hint-content[aria-label="Wellbeing"]', 'Below 25% — needs care.')
            ->keys('button[aria-label="Wellbeing"]', 'Escape')
            ->assertMissing('.help-hint-content[aria-label="Wellbeing"]');
    }
    $page->click('#pet-care button[aria-label="'.$feed.'"]')
        ->click('[role="dialog"] input[value="water"]')
        ->press($start)
        ->assertSeeIn('.pet-care-progress', $water)
        ->assertPresent('#pet-care progress');
    $page->script('window.scrollTo({ top: 0, left: 0, behavior: "instant" })');
    $page->assertScript($toastIsInsideViewport, true);
    $this->travel(5)->seconds();

    /** Advance only the browser clock; its isolated context is discarded after the test. */
    $page->script('performance.now = ((original) => () => original() + 5000)(performance.now.bind(performance))');
    $page->assertMissing('.pet-care-progress')
        ->assertSee($completed);
    $page->script('window.scrollTo({ top: 0, left: 0, behavior: "instant" })');
    $page->assertScript($toastIsInsideViewport, true)
        ->assertPresent('section[aria-label^="'.$notifications.'"]')
        ->assertAttribute('progress[aria-label="'.$hydration.'"]', 'aria-valuetext', '55%')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(fullPage: false, filename: 'care-completion-'.$locale.'-'.$width)
        ->assertNoJavaScriptErrors();

    $receipt = PetCareAction::query()->sole();
    $this->assertDatabaseHas('pet_care_actions', ['id' => $receipt->id, 'completed_at' => now()->toDateTimeString()]);
    $this->assertDatabaseHas('pet_care_actions', ['id' => $receipt->id, 'experience_awarded' => 10]);
    $this->assertDatabaseHas('pets', ['id' => $pet->id, 'hydration' => 55, 'activity' => null]);
    $this->assertDatabaseHas('pet_history_entries', ['source_key' => 'care:'.$receipt->id.':completed']);
    $this->assertDatabaseCount('pet_history_entries', 2);
    expect($owner->fresh()->pet_statistics)->toBe(['care.water' => 1]);
    expect($owner->fresh()->experience)->toBe('10');

    $page->navigate($dashboard)
        ->assertPresent('#pet-care')
        ->assertMissing('.pet-care-progress')
        ->assertNoJavaScriptErrors();
    $this->assertDatabaseCount('pet_care_actions', 1);
    $this->assertDatabaseCount('pet_history_entries', 2);
    expect($owner->fresh()->pet_statistics)->toBe(['care.water' => 1]);
    expect($owner->fresh()->experience)->toBe('10');
})->with([
    'English desktop light' => ['en', 1440, 'light'],
    'English tablet light' => ['en', 768, 'light'],
    'Russian mobile dark' => ['ru', 390, 'dark'],
]);

test('the expanded shop shows illustrated choices and a purchased meal applies its hydration bonus', function () {
    config(['pet_states.decay_per_hour.hydration' => 0]);
    $this->seed([ShopItemSeeder::class, PetHistorySeeder::class]);
    $owner = User::factory()->create(['locale' => 'en', 'coins' => 200]);
    $pet = Pet::factory()->for($owner)->create(['name' => 'Milo', 'satiety' => 25, 'hydration' => 39, 'hydration_max' => 100]);
    $this->actingAs($owner->refresh());

    $page = visit(route('shop.index', absolute: false), ['viewport' => ['width' => 1280, 'height' => 900]]);
    foreach ([
        'Sports equipment' => ['Balance cushion' => 'Energy +3'],
        'Clothing' => ['Cooling vest' => 'Hydration +7'],
        'Collars' => ['Reflective collar' => 'Mood +4'],
        'Leashes' => ['Two-handle leash' => 'Bond +5'],
        'Care' => ['Paw wipes' => 'Cleanliness +13'],
        'Toys' => ['Flying disc' => 'Mood +6', 'Sliding puzzle' => 'Bond +6'],
        'Food' => ['Chicken stew' => 'Hydration +14', 'Pumpkin bites' => 'Satiety +4'],
    ] as $category => $products) {
        $page->click('.shop-category:has-text("'.$category.'")');
        foreach ($products as $name => $bonus) {
            $card = '.shop-item[aria-label="View '.$name.'"]';
            $artwork = json_encode($card.' img', JSON_THROW_ON_ERROR);
            $page->assertSeeIn($card.' .shop-item-bonuses', $bonus)
                ->assertPresent($card.' img')
                ->assertScript("function () {
                    const image = document.querySelector({$artwork});
                    image.loading = 'eager';
                    return image.decode().then(() => image.naturalWidth === 320);
                }");
        }
    }

    $page->click('.shop-item[aria-label="View Chicken stew"]')
        ->assertSeeIn('.shop-price-row', '54 coins')
        ->assertSeeIn('.shop-purchase-panel', 'Nutrient reserve')
        ->press('Buy item')
        ->assertSeeIn('.shop-heading-actions', 'Items in inventory: 1')
        ->assertPresent('.wallet [title="Coins: 146"]')
        ->navigate(route('dashboard', ['pet' => $pet->id], absolute: false))
        ->keys('#pet-care button[aria-label="Feed"]', 'Enter')
        ->assertSeeIn('.pet-care-item-value', 'Chicken stew')
        ->press('Start · 5 sec')
        ->assertSeeIn('.pet-care-progress', 'A portion of food');

    $meal = PetCareAction::query()->where('pet_id', $pet->id)->sole();
    $this->travelTo($meal->ends_at);
    $page->script('performance.now = ((original) => () => original() + 5000)(performance.now.bind(performance))');
    $page->assertMissing('.pet-care-progress')
        ->refresh()
        ->assertAttribute('progress[aria-label="Hydration"]', 'aria-valuetext', '53%')
        ->assertNoJavaScriptErrors();

    $ration = $owner->inventoryItems()->sole();
    expect($ration->remaining_uses)->toBe(6);
    expect(array_column($pet->fresh()->buffs, 'code'))->toContain('balanced_fuel');
    $this->assertDatabaseHas('item_usages', ['inventory_item_id' => $ration->id, 'uses_spent' => 1]);
});

test('a purchased kennel dog can play and train', function (string $breedSlug, string $breedName) {
    $this->seed([DogSeeder::class, ShopItemSeeder::class, TrainingSeeder::class, PetHistorySeeder::class]);
    $breed = Dog::query()->where('breed', $breedSlug)->sole();
    $originalBreed = Dog::query()->where('breed', 'german_shepherd')->sole();
    $precision = Training::query()->where('code', 'precision')->sole();
    $owner = User::factory()->create(['locale' => 'en', 'coins' => 700, 'pet_slots' => 2]);
    $originalDog = Pet::factory()->for($owner)->for($originalBreed)->create(['name' => 'Milo']);
    $this->actingAs($owner->refresh());

    $page = visit(route('shop.index', absolute: false), ['viewport' => ['width' => 1440, 'height' => 900]]);
    $page->click('.shop-category:has-text("Sports equipment")')
        ->click('.shop-item[aria-label="View Training cones"]')
        ->assertSeeIn('.shop-price-row', '60 coins')
        ->press('Buy item')
        ->assertSeeIn('.shop-heading-actions', 'Items in inventory: 1')
        ->click('.shop-heading-actions a:has-text("Buy a dog")')
        ->assertSeeIn('.kennel-heading', 'A new friend for 500 coins')
        ->assertSeeIn('.kennel-availability', 'Free places: 1');

    $cones = $owner->inventoryItems()->sole();
    $breedChoice = 'input[name="dog_id"][aria-label="'.$breedName.'"]';
    $page->click('.breed-choice:has('.$breedChoice.')')
        ->assertChecked($breedChoice)
        ->assertSeeIn('.breed-summary', $breedName)
        ->fill('#pet-name', 'Nova')
        ->press('Take home for 500 coins')
        ->assertSeeIn('.pet-hero h1', 'Nova')
        ->assertSeeIn('.pet-hero-breed', $breedName)
        ->assertPresent('.wallet [title="Coins: 140"]');

    $pet = $owner->pets()->whereKeyNot($originalDog->id)->sole();
    $receipt = KennelPurchase::query()->sole();
    $this->assertDatabaseHas('pets', [
        'id' => $pet->id, 'user_id' => $owner->id, 'dog_id' => $breed->id, 'name' => 'Nova',
    ]);
    $this->assertDatabaseHas('kennel_purchases', [
        'id' => $receipt->id, 'user_id' => $owner->id, 'dog_id' => $breed->id,
        'pet_id' => $pet->id, 'pet_name' => 'Nova', 'price_paid' => 500,
    ]);
    $this->assertDatabaseHas('currency_transactions', [
        'id' => $receipt->currency_transaction_id, 'user_id' => $owner->id,
        'amount' => -500, 'currency' => 'coins', 'reason' => 'kennel_purchase',
    ]);

    $page->click('button[aria-label="Player menu '.$owner->username.'"]')
        ->click('[role="menuitem"]:has-text("Player card")')
        ->assertSeeIn('.player-dog:has(a[aria-label="Open Milo"])', 'German Shepherd')
        ->assertSeeIn('.player-dog:has(a[aria-label="Open Nova"])', $breedName)
        ->click('a[aria-label="Open Nova"]')
        ->assertQueryStringHas('pet', (string) $pet->id)
        ->assertSeeIn('.pet-hero h1', 'Nova')
        ->keys('#pet-care button[aria-label="Play"]', 'Enter')
        ->assertSeeIn('[role="dialog"]', 'Play together')
        ->assertChecked('[role="dialog"] input[value="attention"]')
        ->press('Start · 10 sec')
        ->assertSeeIn('#pet-care .pet-care-progress', 'Play together');

    $play = PetCareAction::query()->where('pet_id', $pet->id)->where('variant', 'attention')->sole();
    $this->travelTo($play->ends_at);
    $page->script('performance.now = ((original) => () => original() + 10000)(performance.now.bind(performance))');
    $page->assertMissing('#pet-care .pet-care-progress')
        ->click('[role="tab"]:has-text("Development")')
        ->click('#pet-training button:has-text("Precision exercises")')
        ->assertSelected('.pet-care-supplies select', (string) $cones->id)
        ->press('Start · 5 sec')
        ->assertSeeIn('#pet-care .pet-care-progress', 'Precision exercises');

    $training = PetCareAction::query()->where('pet_id', $pet->id)->where('variant', 'training:'.$precision->id)->sole();
    $this->travelTo($training->ends_at);
    $page->script('performance.now = ((original) => () => original() + 5000)(performance.now.bind(performance))');
    $page->assertMissing('#pet-care .pet-care-progress')
        ->assertNoJavaScriptErrors()
        ->refresh()
        ->assertQueryStringHas('pet', (string) $pet->id)
        ->assertSeeIn('.pet-hero h1', 'Nova')
        ->click('[role="tab"]:has-text("History")')
        ->assertPresent('.pet-history-entry:has(.pet-history-stage.is-completed):has-text("Attention")')
        ->assertPresent('.pet-history-entry:has(.pet-history-stage.is-completed):has-text("Precision exercises")')
        ->assertNoJavaScriptErrors();

    foreach ([[$play, 'care.attention'], [$training, 'training']] as [$action, $eventCode]) {
        $this->assertDatabaseHas('pet_care_actions', [
            'id' => $action->id, 'user_id' => $owner->id, 'pet_id' => $pet->id,
            'completed_at' => $action->ends_at->toDateTimeString(), 'cancelled_at' => null,
        ]);
        $this->assertDatabaseHas('pet_history_entries', [
            'pet_id' => $pet->id, 'event_code' => $eventCode, 'source_key' => 'care:'.$action->id.':completed',
        ]);
    }
    $this->assertDatabaseCount('pet_care_actions', 2);
    $this->assertDatabaseCount('kennel_purchases', 1);
    $this->assertDatabaseHas('pets', ['id' => $pet->id, 'activity' => null]);
    $this->assertDatabaseHas('item_usages', ['inventory_item_id' => $cones->id, 'uses_spent' => 1]);
    $this->assertDatabaseHas('inventory_items', ['id' => $cones->id, 'remaining_uses' => 19]);
    $trainedPet = $pet->fresh();
    expect($trainedPet->bond)->toBeGreaterThan($pet->bond)
        ->and($trainedPet->obedience)->toBeGreaterThan($pet->obedience)
        ->and($trainedPet->intelligence)->toBeGreaterThan($pet->intelligence);
    expect($owner->fresh()->coins)->toBe(140);
})->with([
    'Border Collie' => ['border_collie', 'Border Collie'],
    'Labrador Retriever' => ['labrador_retriever', 'Labrador Retriever'],
    'Siberian Husky' => ['siberian_husky', 'Siberian Husky'],
    'Beagle' => ['beagle', 'Beagle'],
    'Pembroke Welsh Corgi' => ['pembroke_welsh_corgi', 'Pembroke Welsh Corgi'],
    'Miniature Schnauzer' => ['miniature_schnauzer', 'Miniature Schnauzer'],
    'Whippet' => ['whippet', 'Whippet'],
    'Rottweiler' => ['rottweiler', 'Rottweiler'],
    'Shiba Inu' => ['shiba_inu', 'Shiba Inu'],
    'Newfoundland' => ['newfoundland', 'Newfoundland'],
]);
