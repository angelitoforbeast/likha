<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delete in /finance/supply hides an order or a payment instead of removing it: deleted_at and deleted_by on
 * supply_orders and supply_payments. Rolling back drops the columns, so every hidden row counts again.
 */
return new class extends Migration
{
    private const TABLES = ['supply_orders', 'supply_payments'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasTable($name)) continue;
            if (!Schema::hasColumn($name, 'deleted_at')) {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $table->timestamp('deleted_at')->nullable();
                    $table->index('deleted_at', $name . '_deleted_at_idx');
                });
            }
            if (!Schema::hasColumn($name, 'deleted_by')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->unsignedBigInteger('deleted_by')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasTable($name)) continue;
            if (Schema::hasColumn($name, 'deleted_by')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn('deleted_by'));
            }
            if (Schema::hasColumn($name, 'deleted_at')) {
                Schema::table($name, function (Blueprint $table) use ($name) {
                    $table->dropIndex($name . '_deleted_at_idx');
                    $table->dropColumn('deleted_at');
                });
            }
        }
    }
};
