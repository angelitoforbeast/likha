<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * supply_finance_logs: every change in /finance/supply (suppliers, orders, payments, files, access), one row per
 * changed field: who (user and role at the time), what (action, record, supplier), from what to what. Shaped like
 * item_edit_logs. Append-only: the app never updates or deletes a row. File rows hold the file name only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supply_finance_logs')) return;

        Schema::create('supply_finance_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('role', 60)->nullable();
            $table->string('action', 40);
            $table->string('entity', 20);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('field', 190);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index('created_at', 'supply_finance_logs_created_idx');
            $table->index(['supplier_id', 'created_at'], 'supply_finance_logs_supplier_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supply_finance_logs');
    }
};
