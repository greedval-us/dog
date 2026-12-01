<?php

use App\Models\GameAsset;
use App\Models\User;
use App\Modules\Inventory\ItemArtwork;
use Database\Seeders\DogCatalogueSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Tests\Browser\PreserveBrowserImageBytes;

test('the new product and dog artwork loads and decodes as WebP', function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    Route::getRoutes()->getByName('breeds.image')->middleware(PreserveBrowserImageBytes::class);
    Route::getRoutes()->getByName('assets.image')->middleware(PreserveBrowserImageBytes::class);
    Route::getRoutes()->getByName('pet-scene')->middleware(PreserveBrowserImageBytes::class);
    $this->seed(DogCatalogueSeeder::class);
    $this->actingAs(User::factory()->create(['locale' => 'en']));

    $newBreeds = [
        'border_collie', 'labrador_retriever', 'siberian_husky', 'beagle',
        'pembroke_welsh_corgi', 'miniature_schnauzer', 'whippet', 'rottweiler', 'shiba_inu', 'newfoundland',
    ];
    $newCoatAssets = [
        'dachshund_cream_standing', 'dachshund_cream_sitting',
        'german_shepherd_liver_standing', 'german_shepherd_liver_sitting', 'pit_bull_blue_standing', 'pit_bull_blue_sitting',
    ];
    $newItems = [
        'balance_cushion', 'chicken_stew', 'cooling_vest', 'flying_disc', 'paw_wipes',
        'pumpkin_bites', 'reflective_collar', 'slider_puzzle', 'two_handle_leash',
    ];

    $imageUrls = [];
    foreach ($newBreeds as $breed) {
        foreach (['portrait', 'icon'] as $variant) {
            $imageUrls["breeds/{$breed}/{$variant}.png"] = route('breeds.image', compact('breed', 'variant'), absolute: false);
        }
    }

    $coatAssets = GameAsset::query()
        ->whereHas('dog', fn (Builder $query): Builder => $query->whereIn('breed', $newBreeds))
        ->orWhereIn('code', $newCoatAssets)
        ->get(['id', 'image_path', 'icon_path']);
    foreach ($coatAssets as $asset) {
        $imageUrls[$asset->image_path] ??= route('assets.image', ['asset' => $asset->id, 'variant' => 'image'], absolute: false);
        $imageUrls[$asset->icon_path] ??= route('assets.image', ['asset' => $asset->id, 'variant' => 'icon'], absolute: false);
    }

    foreach ($newItems as $code) {
        $url = ItemArtwork::url($code);
        expect($url)->not->toBeNull($code);
        $imageUrls["images/items/{$code}.webp"] = parse_url($url, PHP_URL_PATH);
    }
    $imageUrls['images/items/everyday-shop-collection.webp'] = '/images/items/everyday-shop-collection.webp';
    expect($imageUrls)->toHaveCount(109);

    $page = visit(route('kennel.index', absolute: false));
    foreach (array_chunk($imageUrls, 10, preserve_keys: true) as $imageBatch) {
        $urls = json_encode($imageBatch, JSON_THROW_ON_ERROR);
        $page->assertScript(<<<JS
            async () => {
                const failures = await Promise.all(Object.entries({$urls}).map(async ([name, url]) => {
                    try {
                        const response = await fetch(url, { cache: 'no-store' });
                        const contentType = response.headers.get('content-type');
                        if (!response.ok || contentType !== 'image/webp') {
                            return name + ': HTTP ' + response.status + ', ' + contentType;
                        }

                        const image = await createImageBitmap(await response.blob());
                        image.close();
                        return null;
                    } catch (error) {
                        return name + ': ' + error.message;
                    }
                }));

                return failures.filter(Boolean);
            }
            JS, []);
    }
    $page->assertScript(<<<'JS'
        async () => {
            const portraits = [...document.querySelectorAll('.breed-choice .breed-artwork-portrait img')];
            await Promise.all(portraits.map((image) => {
                image.loading = 'eager';
                return image.decode();
            }));
            return portraits.filter((image) => image.naturalWidth > 0).length;
        }
        JS, 13)
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'new-artwork-kennel-webp');
});
