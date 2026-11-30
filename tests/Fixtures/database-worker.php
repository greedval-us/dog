<?php

use App\Models\User;
use App\Modules\Appearance\Actions\PurchasePetAsset;
use App\Modules\Appearance\DTO\PurchaseAssetData;
use App\Modules\Appearance\Enums\AssetCurrency;
use App\Modules\Kennel\Actions\AdoptStarterPet;
use App\Modules\Kennel\Actions\PurchaseKennelPet;
use App\Modules\Kennel\DTO\AdoptStarterPetData;
use App\Modules\Kennel\DTO\PurchaseKennelPetData;
use App\Modules\Kennel\Exceptions\AdoptionUnavailable;
use App\Modules\Kennel\Exceptions\StarterPetAlreadyClaimed;
use App\Modules\Pets\Actions\CompleteDogWork;
use App\Modules\Pets\Actions\CompletePetCare;
use App\Modules\Pets\Actions\GenerateDogWorkBoard;
use App\Modules\Pets\Actions\PurchasePetSlot;
use App\Modules\Pets\Actions\PurchaseVeterinaryService;
use App\Modules\Pets\Actions\RetirePet;
use App\Modules\Pets\Actions\StartDogWork;
use App\Modules\Pets\Actions\StartPetCare;
use App\Modules\Pets\Calculators\RegulatedEventResults;
use App\Modules\Pets\DTO\PurchasePetSlotData;
use App\Modules\Pets\DTO\PurchaseVeterinaryServiceData;
use App\Modules\Pets\DTO\StartDogWorkData;
use App\Modules\Pets\Enums\VeterinaryService;
use App\Modules\Pets\Exceptions\PetUnavailable;
use App\Modules\Pets\Services\GameEventProcessor;
use App\Modules\Pets\Services\PetLifecycle;
use App\Modules\Players\Exceptions\InsufficientFunds;
use App\Modules\Players\Services\PlayerWallet;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\ObservedEventResults;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    throw new RuntimeException('Database workers may only run in the testing environment.');
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'event-settle') {
    $testingStorage = realpath(storage_path('framework/testing/disks/local'));
    if (($input['connection']['url'] ?? '') !== ''
        || ! in_array($input['connection']['database'], ['dog_test', 'dog_test_refactoring'], true)
        || $input['connection'] !== config('database.connections.pgsql')
        || $testingStorage === false || realpath($input['storage']) !== $testingStorage
        || ! preg_match('/^dog-test-[a-f0-9-]{36}$/D', $input['name'])) {
        throw new RuntimeException('Event workers require isolated test storage and database.');
    }
}
config([
    'database.default' => 'pgsql',
    'database.connections.pgsql' => $input['connection'],
    'filesystems.disks.local.root' => $input['storage'],
]);
DB::purge('pgsql');
if ($input['action'] === 'event-settle' && DB::connection('pgsql')->getDatabaseName() !== $input['connection']['database']) {
    throw new RuntimeException('Resolved event worker database differs from the isolated test database.');
}
DB::select("SELECT set_config('application_name', ?, false)", [$input['name']]);
DB::statement("SET lock_timeout = '12s'");
$user = User::query()->findOrFail($input['user_id']);
if (isset($input['at'])) {
    Date::setTestNow($input['at']);
}

try {
    if ($input['action'] === 'event-settle') {
        $call = 0;
        $app->instance(RegulatedEventResults::class, new ObservedEventResults(app(RegulatedEventResults::class),
            function (int $depth) use (&$call, $input): void {
                $path = $input['name'].'/'.++$call;
                $disk = Storage::disk('local');
                $disk->put($path.'.ready', (string) $depth);
                if ($call <= $input['pauses']) {
                    $deadline = microtime(true) + 10;
                    while (! $disk->exists($path.'.release')) {
                        if (microtime(true) >= $deadline) {
                            throw new RuntimeException('Event calculation barrier timed out.');
                        }
                        usleep(10000);
                    }
                }
            }));
        $processor = app(GameEventProcessor::class);
        echo $input['owner_scope'] ? $processor->processForOwner($user) : $processor->processDue();
        exit(0);
    }
    $result = match ($input['action']) {
        'slot' => app(PurchasePetSlot::class)->handle($user, new PurchasePetSlotData(2, 'coins', 100)),
        'wallet' => app(PlayerWallet::class)->change($user, 'coins', -80, $input['name'], 'purchase'),
        'appearance' => app(PurchasePetAsset::class)->handle($user, $input['pet_id'], new PurchaseAssetData($input['asset_id'], 100, AssetCurrency::Coins)),
        'care-start' => app(StartPetCare::class)->handle($user, $input['pet_id'], $input['variant'], $input['items'], $input['token']),
        'care-complete' => app(CompletePetCare::class)->handle($user, $input['pet_id'], $input['token']),
        'boarding-sync' => (function () use ($user): bool {
            app(PetLifecycle::class)->synchronizeOwner($user);

            return true;
        })(),
        'retire' => app(RetirePet::class)->handle($user, $input['pet_id']),
        'dog-work-board' => app(GenerateDogWorkBoard::class)->handle(),
        'dog-work-start' => app(StartDogWork::class)->handle($user, $input['pet_id'], new StartDogWorkData($input['offer_id'], $input['token'])),
        'dog-work-complete' => app(CompleteDogWork::class)->handle($user, $input['token']),
        'kennel' => app(PurchaseKennelPet::class)->handle($user, new PurchaseKennelPetData($input['dog_id'], 'Luna', 500, $input['token'])),
        'starter-adoption' => app(AdoptStarterPet::class)->handle($user, new AdoptStarterPetData($input['dog_id'], 'Luna')),
        'veterinarian' => app(PurchaseVeterinaryService::class)->handle($user, new PurchaseVeterinaryServiceData(
            $input['pet_id'], VeterinaryService::from($input['service']), $input['episode_id'] ?? null, $input['price'], $input['token'],
        )),
    };
    echo $input['action'] === 'care-complete' ? ($result ? 'applied' : 'replayed') : 'ok';
} catch (InsufficientFunds) {
    echo 'insufficient';
} catch (PetUnavailable|AdoptionUnavailable|StarterPetAlreadyClaimed) {
    echo 'unavailable';
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage());
    exit(1);
}
