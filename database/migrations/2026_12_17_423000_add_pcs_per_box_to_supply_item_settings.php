<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 423: supply_item_settings.pcs_per_box, pieces in one box of the item (NULL = not set). A current setting per
 * item key and company (the row's host_scope): /finance/supply shows Boxes = Qty ÷ Pcs/box on every line of the item,
 * old orders too. Additive and nullable: no row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supply_item_settings') || Schema::hasColumn('supply_item_settings', 'pcs_per_box')) return;

        Schema::table('supply_item_settings', function (Blueprint $table) {
            $table->unsignedInteger('pcs_per_box')->nullable();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('supply_item_settings') || !Schema::hasColumn('supply_item_settings', 'pcs_per_box')) return;

        Schema::table('supply_item_settings', function (Blueprint $table) {
            $table->dropColumn('pcs_per_box');
        });
    }
};
