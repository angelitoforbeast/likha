<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 432: cpp_snapshots.cods, the page's CODs that day when the snapshot was saved (comma-separated unique values, the
 * same way item_names is stored). NULL = a snapshot saved before this column: the Snapshot popup fills it from that day's
 * orders and marks it. Nullable, no default and appended last (no after()), so MySQL 8 adds it with ALGORITHM=INSTANT:
 * a metadata change that does not rebuild or copy the table (which grows every hour with the H00..H23 rows). No row is
 * written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cpp_snapshots') || Schema::hasColumn('cpp_snapshots', 'cods')) return;

        Schema::table('cpp_snapshots', function (Blueprint $table) {
            $table->text('cods')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cpp_snapshots') || !Schema::hasColumn('cpp_snapshots', 'cods')) return;

        Schema::table('cpp_snapshots', function (Blueprint $table) {
            $table->dropColumn('cods');
        });
    }
};
