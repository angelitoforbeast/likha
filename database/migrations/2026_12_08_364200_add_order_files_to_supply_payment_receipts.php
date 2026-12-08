<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery report files of an order live in supply_payment_receipts too: supply_payment_id becomes nullable, and a
 * row belongs either to a payment (supply_payment_id) or to an order (supply_order_id). uploaded_by = who added it.
 *
 * down() removes the order-file rows (their files stay on disk) before supply_payment_id is NOT NULL again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supply_payment_receipts')) return;

        if (!Schema::hasColumn('supply_payment_receipts', 'supply_order_id')) {
            // The payment FK is dropped and added back around the change, so MySQL never refuses to alter a column
            // that a foreign key uses.
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->dropForeign(['supply_payment_id']);
            });
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->unsignedBigInteger('supply_payment_id')->nullable()->change();
            });
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->foreign('supply_payment_id')->references('id')->on('supply_payments')->cascadeOnDelete();
                $table->foreignId('supply_order_id')->nullable()->after('supply_payment_id')
                    ->constrained('supply_orders')->cascadeOnDelete();
            });
        }

        if (!Schema::hasColumn('supply_payment_receipts', 'uploaded_by')) {
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->unsignedBigInteger('uploaded_by')->nullable()->after('path');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('supply_payment_receipts')) return;

        if (Schema::hasColumn('supply_payment_receipts', 'uploaded_by')) {
            Schema::table('supply_payment_receipts', fn (Blueprint $table) => $table->dropColumn('uploaded_by'));
        }

        if (Schema::hasColumn('supply_payment_receipts', 'supply_order_id')) {
            DB::table('supply_payment_receipts')->whereNull('supply_payment_id')->delete();
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->dropForeign(['supply_order_id']);
                $table->dropColumn('supply_order_id');
            });
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->dropForeign(['supply_payment_id']);
            });
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->unsignedBigInteger('supply_payment_id')->nullable(false)->change();
            });
            Schema::table('supply_payment_receipts', function (Blueprint $table) {
                $table->foreign('supply_payment_id')->references('id')->on('supply_payments')->cascadeOnDelete();
            });
        }
    }
};
