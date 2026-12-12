<?php

use App\Modules\Inventory\Services\InventoryConsumption;
use App\Modules\Onboarding\QuestJournal;
use App\Modules\Onboarding\Services\RecordQuestEvent;
use App\Modules\Pets\Services\DogWorkCompletion;
use App\Modules\Pets\Services\Events\FreezeEventField;
use App\Modules\Pets\Services\Events\GameEventRoster;
use App\Modules\Pets\Services\Events\GameEventSchedule;
use App\Modules\Pets\Services\Events\GameEventScheduleWriter;
use App\Modules\Pets\Services\Events\GameEventSlots;
use App\Modules\Pets\Services\Events\GroupRingField;
use App\Modules\Pets\Services\Events\PriorPetActivity;
use App\Modules\Pets\Services\GameEventAdmission;
use App\Modules\Pets\Services\GameEventEquipment;
use App\Modules\Pets\Services\GameEventFreezing;
use App\Modules\Pets\Services\GameEventParticipants;
use App\Modules\Pets\Services\GameEventSettlement;
use App\Modules\Pets\Services\PetActivityManager;
use App\Modules\Pets\Services\PetCareCompletion;
use App\Modules\Pets\Services\PetCarePreparation;
use App\Modules\Pets\Services\PetDiseaseTracker;
use App\Modules\Pets\Services\PetEventReservation;
use App\Modules\Pets\Services\PetHistoryRecorder;
use App\Modules\Pets\Services\PetLifecycle;
use App\Modules\Pets\Services\PetLifecycleSynchronization;
use App\Modules\Pets\Services\PetStateSynchronizer;
use App\Modules\Pets\Services\PetTrainingPreparation;
use App\Modules\Pets\Services\PuppyPlacementService;
use App\Modules\Pets\Services\VeterinaryCare;
use App\Modules\Pets\Services\VeterinaryVisitPreparation;
use App\Modules\Players\Services\PlayerNotifications;
use App\Modules\Players\Services\PlayerProgress;
use App\Modules\Players\Services\PlayerWallet;

$moduleDirectories = glob(dirname(__DIR__, 2).'/app/Modules/*', GLOB_ONLYDIR);
$modules = array_map(fn (string $directory): string => 'App\\Modules\\'.basename($directory), $moduleDirectories);
$layers = [];
$publicOperations = [
    RecordQuestEvent::class,
    PetLifecycle::class,
    PlayerWallet::class,
    PlayerProgress::class,
    PlayerNotifications::class,
    InventoryConsumption::class,
];

foreach (['Actions', 'Queries', 'DTO', 'Enums', 'Calculators', 'Generators', 'Services'] as $layer) {
    $layers[$layer] = array_map(
        fn (string $directory): string => 'App\\Modules\\'.basename(dirname($directory)).'\\'.$layer,
        glob(dirname(__DIR__, 2).'/app/Modules/*/'.$layer, GLOB_ONLYDIR),
    );
}

arch('modules do not depend on HTTP requests or build HTTP responses')
    ->expect('App\Modules')
    ->not->toUse(['App\Http', 'Illuminate\Http', 'Inertia', 'request', 'response', 'redirect', 'abort', 'abort_if', 'abort_unless', 'session']);

arch('public lifecycle operation hides locked persistence and care receipt details')
    ->expect(PetLifecycle::class)
    ->not->toHavePublicMethodsBesides(['__construct', 'synchronizeOwner', 'assertCanAdvance']);

foreach (['App\Http', 'App\Console', 'App\Jobs'] as $namespace) {
    arch($namespace.' does not bypass Pets scenario transaction owners')
        ->expect($namespace)
        ->not->toUse([
            PetLifecycleSynchronization::class,
            PetStateSynchronizer::class,
            PetActivityManager::class,
            PetCarePreparation::class,
            PetTrainingPreparation::class,
            PetCareCompletion::class,
            DogWorkCompletion::class,
            VeterinaryCare::class,
            VeterinaryVisitPreparation::class,
            PetDiseaseTracker::class,
            PetHistoryRecorder::class,
            PetEventReservation::class,
            GameEventAdmission::class,
            GameEventParticipants::class,
            GameEventEquipment::class,
            GameEventSchedule::class,
            GameEventScheduleWriter::class,
            GameEventSlots::class,
            FreezeEventField::class,
            GroupRingField::class,
            PriorPetActivity::class,
            GameEventRoster::class,
            GameEventFreezing::class,
            GameEventSettlement::class,
            PuppyPlacementService::class,
        ]);
}

arch('event freezing exposes only its processor-owned phase')
    ->expect(GameEventFreezing::class)
    ->not->toHavePublicMethodsBesides(['__construct', 'freeze']);

arch('event settlement exposes only its processor-owned phase')
    ->expect(GameEventSettlement::class)
    ->not->toHavePublicMethodsBesides(['__construct', 'settle']);

foreach ($layers['DTO'] as $namespace) {
    arch($namespace.' module DTOs are immutable and independent of the application operations')
        ->expect($namespace)
        ->toBeFinal()
        ->toBeReadonly()
        ->not->toUse(['App\Actions', ...$layers['Actions'], ...$layers['Queries'], ...$layers['Services']]);
}

foreach ($layers['Queries'] as $namespace) {
    arch($namespace.' queries do not invoke write actions or gameplay services')
        ->expect($namespace)
        ->not->toUse(['App\Actions', ...$layers['Actions'], ...$layers['Services']]);
}

arch('models do not orchestrate application operations or depend on HTTP')
    ->expect('App\Models')
    ->not->toUse([
        'App\Http', 'App\Actions', 'Inertia',
        ...$layers['Actions'], ...$layers['Queries'], ...$layers['Services'],
    ]);

arch('Fortify actions remain independent of HTTP requests and Inertia')
    ->expect('App\Actions')
    ->not->toUse(['App\Http', 'Illuminate\Http', 'Inertia', 'request', 'response', 'session']);

foreach ($layers['Enums'] as $namespace) {
    arch($namespace.' domain enums are string backed and independent of the other application layers')
        ->expect($namespace)
        ->toBeStringBackedEnums()
        ->not->toUse(['App\Models', 'App\Actions', 'Illuminate', ...$layers['DTO'], ...$layers['Actions'], ...$layers['Queries'], ...$layers['Services']]);
}

foreach ([...$layers['Calculators'], ...$layers['Generators']] as $namespace) {
    arch($namespace.' calculations and generators do not load application state or access the framework')
        ->expect($namespace)
        ->not->toUse([
            'App\Models', 'App\Providers', 'App\Actions', 'Illuminate', 'Carbon',
            'app', 'resolve', 'config', 'auth', 'cache', 'event', 'dispatch',
            'now', 'today', 'time', 'microtime', 'date', 'rand', 'mt_rand', 'random_int', 'random_bytes',
            ...$layers['Actions'], ...$layers['Queries'], ...$layers['Services'],
        ]);
}

foreach ($layers['Calculators'] as $namespace) {
    arch($namespace.' calculators are deterministic and do not draw random values')
        ->expect($namespace)
        ->not->toUse(['Random', ...$layers['Generators']]);
}

foreach ($modules as $module) {
    $otherOperations = $module === 'App\\Modules\\Onboarding' ? [] : [QuestJournal::class];

    foreach (array_diff($modules, [$module]) as $otherModule) {
        foreach (['Actions', 'Queries', 'Generators'] as $layer) {
            $otherOperations[] = $otherModule.'\\'.$layer;
        }

        $serviceDirectory = dirname(__DIR__, 2).'/'.str_replace('\\', '/', str_replace('App\\', 'app\\', $otherModule)).'/Services';
        if (is_dir($serviceDirectory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($serviceDirectory, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($serviceDirectory) + 1, -4);
                $service = $otherModule.'\\Services\\'.str_replace('/', '\\', $relative);
                if (! in_array($service, $publicOperations, true)) {
                    $otherOperations[] = $service;
                }
            }
        }
    }

    arch($module.' does not call another module application operations')
        ->expect($module)
        ->not->toUse($otherOperations);
}
