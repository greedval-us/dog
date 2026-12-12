<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $events = [
            'ownership_changed' => ['ru' => 'Смена владельца', 'en' => 'New owner'],
            'surrendered' => ['ru' => 'Передача в приют', 'en' => 'Transferred to a shelter'],
        ];

        foreach ($events as $code => $name) {
            DB::table('pet_history_events')->insertOrIgnore([
                'code' => $code,
                'kind' => 'action',
                'name' => json_encode($name, JSON_THROW_ON_ERROR),
                'cooldown_minutes' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Keep catalogue rows on rollback because they may predate this migration or have been edited.
     */
    public function down(): void {}
};
