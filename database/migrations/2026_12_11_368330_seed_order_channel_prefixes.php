<?php

use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c, amendment 368c-6: the server's own company gets its order channels (`4ro,tele,tcp,rid`): order "page"
 * names that are not Facebook pages (telesales, resellers, manual entry). The row is written only when it is missing,
 * so an owner's edit is never overwritten and a rerun changes nothing. Other companies get their list on the owner's
 * screen. down() leaves the row: it may hold the owner's edits.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        $key = OrderChannels::settingKey(Company::default());
        if (DB::table('app_settings')->where('key', $key)->exists()) return;
        DB::table('app_settings')->insert(['key' => $key, 'value' => OrderChannels::SEED, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
    }
};
