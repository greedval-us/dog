<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DogCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call([DogSeeder::class, BreedingCatalogueSeeder::class, GameAssetSeeder::class]);
        }, attempts: 3);
    }
}
