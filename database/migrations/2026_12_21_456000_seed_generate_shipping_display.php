<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 456 (amendments 456-1..3): Likha and Incepxion may hold the shipping fee amount back to a later step of Generate
 * (Main Flow, Loop 1, Loop 2 or Loop 3). Their row `company.<slug>.generate.shipping_display` = "later" is written only
 * where it is absent, so a value a platform admin already set is kept and a second run writes nothing. Every other
 * company has no row: the fee shows in the Main Flow. Data only, no new table.
 */
return new class extends Migration
{
    private const COMPANIES = ['likha', 'incepxion'];

    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        foreach (self::COMPANIES as $co) {
            $key = 'company.' . $co . '.generate.shipping_display';
            if (DB::table('app_settings')->where('key', $key)->exists()) continue;
            DB::table('app_settings')->insert(['key' => $key, 'value' => 'later', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Only the rows this migration would write: a value an admin changed afterwards is left alone.
        foreach (self::COMPANIES as $co) {
            DB::table('app_settings')->where('key', 'company.' . $co . '.generate.shipping_display')->where('value', 'later')->delete();
        }
    }
};
