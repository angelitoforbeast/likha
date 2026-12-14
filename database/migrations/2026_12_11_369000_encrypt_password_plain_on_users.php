<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 369 made `users.password_plain` a `text` column for an encrypted password copy. Spec 379 keeps no copy at all
 * (2026_12_15_379200_clear_password_copies sets every value to NULL), so this migration now changes only the column
 * type and never reads or writes a value.
 *
 * up(): the column becomes `text`. down(): back to string(255) only when every value fits, so nothing is ever cut.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->hasColumn()) {
            return;
        }

        Schema::table('users', function (Blueprint $t) {
            $t->text('password_plain')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (!$this->hasColumn()) {
            return;
        }

        $longest = (int) DB::table('users')->whereNotNull('password_plain')
            ->max(DB::raw('LENGTH(password_plain)'));
        if ($longest <= 255) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('password_plain', 255)->nullable()->change();
            });
        }
    }

    private function hasColumn(): bool
    {
        return Schema::hasTable('users') && Schema::hasColumn('users', 'password_plain');
    }
};
