<?php

use App\Models\Dog;
use App\Models\Pet;
use App\Models\PetSaleListing;
use App\Models\PetSalePurchase;
use App\Models\User;
use Database\Seeders\DogSeeder;
use Database\Seeders\GameAssetSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Pest\Browser\Api\AwaitableWebpage;
use Tests\Browser\PreserveBrowserImageBytes;

beforeEach(function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    Route::getRoutes()->getByName('assets.image')->middleware(PreserveBrowserImageBytes::class);
    $this->freezeSecond();
});

test('a dog of each new breed can be sold to another player through the market', function (string $breed) {
    $this->seed([DogSeeder::class, GameAssetSeeder::class]);
    $dog = Dog::query()->where('breed', $breed)->sole();
    $seller = User::factory()->create(['username' => 'market_seller', 'locale' => 'en', 'coins' => 20]);
    $buyer = User::factory()->create(['username' => 'market_buyer', 'locale' => 'en', 'coins' => 500]);
    $pet = Pet::factory()->for($seller)->for($dog)->create(['name' => 'Milo']);

    $login = route('login', absolute: false);
    $dashboard = route('dashboard', ['pet' => $pet->id], absolute: false);
    $market = route('pet-market.index', absolute: false);
    $signIn = function (User $player) use ($login): AwaitableWebpage {
        return visit($login)
            ->fill('#email', $player->email)
            ->fill('#password', 'password')
            ->click('[data-test="login-button"]')
            ->assertSeeIn('.topbar-greeting strong', $player->username);
    };
    $signOut = function (AwaitableWebpage $page) use ($login): void {
        $page->click('.profile-link')
            ->click('[data-test="logout-button"]')
            ->assertPathIs('/')
            ->navigate($login)
            ->assertPresent('#email');
    };

    $sellerPage = $signIn($seller);
    $sellerListing = '[aria-label="Your listings"] .pet-market-card';
    $sellerPage->navigate($dashboard)
        ->assertSeeIn('.pet-hero h1', $pet->name)
        ->assertPresent('.wallet [title="Coins: 20"]')
        ->fill('#sale-price-'.$pet->id, '137')
        ->press('List for sale')
        ->assertSeeIn($sellerListing, $pet->name)
        ->assertSeeIn($sellerListing, $dog->name['en'])
        ->assertSeeIn($sellerListing.' .pet-market-price', '137 coins')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: 'dog-market-'.$breed.'-listed');

    $listing = PetSaleListing::query()->where('pet_id', $pet->id)->sole();
    $this->assertDatabaseHas('pet_sale_listings', [
        'id' => $listing->id, 'user_id' => $seller->id, 'price' => 137, 'is_active' => true,
    ]);
    $this->assertDatabaseCount('currency_transactions', 0);
    $signOut($sellerPage);

    $buyerPage = $signIn($buyer);
    $availableListing = '[aria-label="Dogs looking for a new home"] .pet-market-card';
    $buyerPage->navigate($market)
        ->assertPresent('.wallet [title="Coins: 500"]')
        ->assertSeeIn($availableListing, $pet->name)
        ->assertSeeIn($availableListing, $dog->name['en'])
        ->assertSeeIn($availableListing, $seller->username)
        ->press('Buy this dog')
        ->assertSeeIn('[role="dialog"]', 'Take Milo home?')
        ->press('Buy for 137 coins')
        ->assertSeeIn('.pet-hero h1', $pet->name)
        ->assertSeeIn('.pet-hero', $dog->name['en'])
        ->assertPresent('.wallet [title="Coins: 363"]')
        ->refresh()
        ->assertSeeIn('.topbar-greeting strong', $buyer->username)
        ->assertSeeIn('.pet-hero h1', $pet->name)
        ->assertPresent('.pet-slot-action[aria-label="Milo"][aria-current="page"]')
        ->assertPresent('.wallet [title="Coins: 363"]')
        ->assertPresent('.pet-hero-portrait img')
        ->assertNoBrokenImages()
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: 'dog-market-'.$breed.'-buyer');

    $buyerPage->navigate(route('players.show', ['user' => $buyer->username], absolute: false))
        ->assertSeeIn('.player-dogs .player-dog', $pet->name)
        ->assertSeeIn('.player-dogs .player-dog', $dog->name['en'])
        ->navigate($market)
        ->assertSee('No dogs are listed right now.')
        ->assertMissing($availableListing);
    $signOut($buyerPage);

    $signIn($seller)
        ->assertPresent('.wallet [title="Coins: 157"]')
        ->assertMissing('.pet-slot-action[aria-label="Milo"]')
        ->click('.notification-bell')
        ->assertSeeIn('.notification-item', 'Milo was sold for 137 coins. The payment has been added to your balance.')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: false, filename: 'dog-market-'.$breed.'-seller');

    $purchase = PetSalePurchase::query()->where('listing_id', $listing->id)->sole();
    $this->assertDatabaseHas('pet_sale_purchases', [
        'id' => $purchase->id, 'pet_id' => $pet->id, 'seller_id' => $seller->id, 'buyer_id' => $buyer->id, 'price_paid' => 137,
    ]);
    $this->assertDatabaseHas('pets', ['id' => $pet->id, 'user_id' => $buyer->id, 'dog_id' => $dog->id]);
    $this->assertDatabaseHas('pet_sale_listings', ['id' => $listing->id, 'is_active' => false]);
    $operation = 'pet-sale:'.$buyer->id.':'.$purchase->token;
    $this->assertDatabaseHas('currency_transactions', [
        'user_id' => $buyer->id, 'currency' => 'coins', 'amount' => -137, 'balance_before' => 500, 'balance_after' => 363,
        'operation_key' => $operation, 'reason' => 'pet_purchase',
    ]);
    $this->assertDatabaseHas('currency_transactions', [
        'user_id' => $seller->id, 'currency' => 'coins', 'amount' => 137, 'balance_before' => 20, 'balance_after' => 157,
        'operation_key' => $operation, 'reason' => 'pet_sale',
    ]);
    $this->assertDatabaseCount('pet_sale_purchases', 1);
    $this->assertDatabaseCount('currency_transactions', 2);
})->with([
    'border_collie',
    'labrador_retriever',
    'siberian_husky',
    'beagle',
    'pembroke_welsh_corgi',
    'miniature_schnauzer',
    'whippet',
    'rottweiler',
    'shiba_inu',
    'newfoundland',
]);
