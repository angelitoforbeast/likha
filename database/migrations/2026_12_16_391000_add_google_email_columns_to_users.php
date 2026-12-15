<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 391, two nullable columns on `users` beside 379's `google_subject` (a column, not a table):
 * - `google_email`: the verified Gmail of the linked Google account (lower case), shown masked on the profile and the
 *   accounts screen;
 * - `google_pending_email`: a Gmail the Owner, a CEO or an Admin set for the person, waiting for that person's first
 *   Google sign-in with it (lower case, unique: one Gmail waits for one account).
 * Nullable columns at the end and one secondary index: online on MySQL 8.4 (INSTANT / INPLACE), no long lock on `users`.
 * Rerun-safe; down() drops what this added.
 */
return new class extends Migration
{
    private const PENDING_INDEX = 'users_google_pending_email_unique';

    public function up(): void
    {
        if (!Schema::hasTable('users')) return;
        if (!Schema::hasColumn('users', 'google_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('google_email', 255)->nullable();
            });
        }
        if (!Schema::hasColumn('users', 'google_pending_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('google_pending_email', 255)->nullable();
            });
            Schema::table('users', function (Blueprint $t) {
                $t->unique('google_pending_email', self::PENDING_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('users')) return;
        if (Schema::hasColumn('users', 'google_pending_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropUnique(self::PENDING_INDEX);
            });
            Schema::table('users', function (Blueprint $t) {
                $t->dropColumn('google_pending_email');
            });
        }
        if (Schema::hasColumn('users', 'google_email')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropColumn('google_email');
            });
        }
    }
};
