<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class GameCatalogueSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            DogCatalogueSeeder::class,
            CharacterTraitSeeder::class,
            ShopItemSeeder::class,
            AmmunitionSeeder::class,
            ItemEffectRuleSeeder::class,
            WorkTypeSeeder::class,
            TrainingSeeder::class,
            DogWorkTypeSeeder::class,
            DiseaseSeeder::class,
            PetHistorySeeder::class,
            AchievementSeeder::class,
        ]);
    }
}
