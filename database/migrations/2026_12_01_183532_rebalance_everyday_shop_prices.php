<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $prices = [
            'training_cones' => [90, 60],
            'agility_bar' => [150, 110],
            'agility_tunnel' => [120, 165],
            'leather_collar' => [100, 150],
            'retractable_leash' => [120, 150],
            'gentle_shampoo' => [70, 50],
            'snuffle_mat' => [70, 90],
        ];

        foreach ($prices as $code => [$previousPrice, $price]) {
            DB::table('shop_offers')
                ->where('currency', 'coins')
                ->whereNull('restock_interval_hours')
                ->where('price', $previousPrice)
                ->whereIn('item_id', DB::table('items')->select('id')->where('code', $code))
                ->update(['price' => $price]);
        }
    }

    /**
     * Later catalogue edits may use these prices, so price changes require a forward migration.
     */
    public function down(): void {}
};
