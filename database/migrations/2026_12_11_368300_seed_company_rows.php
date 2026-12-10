<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368 (amendment 368-1): the first two companies, as app_settings rows. The only place outside the tests that
 * names them; adding a company later is adding rows like these, no code change.
 *
 * insertOrIgnore: a row already there (changed by hand) is kept. ref_prefix is today's J&T order reference prefix on
 * both servers, so a booking keeps the reference it had before. No mail-from rows: those come from each server's env
 * with `php artisan company:import-env`.
 */
return new class extends Migration
{
    private const ROWS = [
        'company.likha.name' => 'Likha',
        'company.likha.url' => 'https://likhaaitech.com',
        'company.likha.ref_prefix' => 'LIKHA',
        'company.incepxion.name' => 'Incepxion',
        'company.incepxion.url' => 'https://incepxion.pro',
        'company.incepxion.ref_prefix' => 'LIKHA',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        $now = now();
        foreach (self::ROWS as $key => $value) {
            DB::table('app_settings')->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
        self::forget();
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        foreach (self::ROWS as $key => $value) DB::table('app_settings')->where('key', $key)->where('value', $value)->delete();
        self::forget();
    }

    private static function forget(): void
    {
        try {
            Cache::forget('company:rows:v1');
        } catch (\Throwable) {
        }
    }
};
