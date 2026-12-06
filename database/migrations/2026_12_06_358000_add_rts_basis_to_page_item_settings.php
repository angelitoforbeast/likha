<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 358: the person who sets an RTS% tags it as 'updated' (based on data) or 'placeholder'
 * (no data yet). NULL = saved before this column existed, so it shows no tag. Display and
 * record only: nothing computes with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('page_item_settings') && !Schema::hasColumn('page_item_settings', 'rts_basis')) {
            Schema::table('page_item_settings', function (Blueprint $t) {
                $t->string('rts_basis', 16)->nullable()->after('rts_pct');
            });
        }
        if (Schema::hasTable('page_item_settings_log')) {
            Schema::table('page_item_settings_log', function (Blueprint $t) {
                if (!Schema::hasColumn('page_item_settings_log', 'old_rts_basis')) {
                    $t->string('old_rts_basis', 16)->nullable()->after('new_rts_pct');
                }
                if (!Schema::hasColumn('page_item_settings_log', 'new_rts_basis')) {
                    $t->string('new_rts_basis', 16)->nullable()->after('old_rts_basis');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('page_item_settings', 'rts_basis')) {
            Schema::table('page_item_settings', fn (Blueprint $t) => $t->dropColumn('rts_basis'));
        }
        foreach (['old_rts_basis', 'new_rts_basis'] as $col) {
            if (Schema::hasColumn('page_item_settings_log', $col)) {
                Schema::table('page_item_settings_log', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
