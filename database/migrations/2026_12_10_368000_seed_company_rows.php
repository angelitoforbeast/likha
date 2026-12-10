<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368 (amendment 368-1): the first two companies (database/companies.php), as app_settings rows; adding a company
 * later is adding rows like these, no code change.
 *
 * Runs before the 368 ALTER migrations (review fix 1), and nothing depends on it having run: without these rows the
 * company list is the same two companies from config/company.php.
 *
 * insertOrIgnore: a row already there (changed by hand) is kept. No mail-from rows: those come from each server's env
 * with `php artisan company:import-env`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        $now = now();
        foreach (self::rows() as $key => $value) {
            DB::table('app_settings')->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
        }
        self::forget();
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        foreach (self::rows() as $key => $value) DB::table('app_settings')->where('key', $key)->where('value', $value)->delete();
        self::forget();
    }

    /** @return array<string, string> company.<slug>.<field> => value */
    private static function rows(): array
    {
        $out = [];
        foreach (require database_path('companies.php') as $slug => $fields) {
            foreach ($fields as $field => $value) $out["company.{$slug}.{$field}"] = (string) $value;
        }

        return $out;
    }

    private static function forget(): void
    {
        try {
            Cache::forget('company:rows:v1');
        } catch (\Throwable) {
        }
    }
};
