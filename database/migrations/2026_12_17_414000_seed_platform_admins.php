<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 414: the first platform admin (app_settings `platform.admin_user_ids`, a JSON list of user ids). The owner's own
 * account, the Likha Owner 1000000001 linked to his Gmail, when this database has it; else the platform owner of spec 379
 * (`platform.owner_user_id`); else nobody yet (`php artisan platform:admins --add=<id>`). An existing list is kept.
 * No new table: one app_settings row, as the company rows (368-1) and the platform owner (379).
 */
return new class extends Migration
{
    private const KEY = 'platform.admin_user_ids';
    private const FIRST = 1000000001;

    public function up(): void
    {
        if (!Schema::hasTable('app_settings') || DB::table('app_settings')->where('key', self::KEY)->exists()) return;
        $id = 0;
        if (Schema::hasTable('users') && DB::table('users')->where('id', self::FIRST)->exists()) {
            $id = self::FIRST;
        } else {
            $owner = (int) (DB::table('app_settings')->where('key', 'platform.owner_user_id')->value('value') ?? 0);
            if ($owner > 0 && Schema::hasTable('users') && DB::table('users')->where('id', $owner)->exists()) $id = $owner;
        }
        if ($id === 0) return;
        DB::table('app_settings')->insert(['key' => self::KEY, 'value' => json_encode([$id]), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('app_settings')->where('key', self::KEY)->delete();
    }
};
