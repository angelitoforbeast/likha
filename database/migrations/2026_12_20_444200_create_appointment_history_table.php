<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 444: the history of a booking or a blocked time, append-only (rows are only inserted): who (a user, or
 * "Messenger" / "System"), when (Manila), the action and what changed (JSON: field => [old, new]). No existing log
 * table fits (org_change_logs is the org chart's; the others are order and item logs). The row's company is its
 * appointment's (read through the appointment only). New and empty: a plain `migrate`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointment_history')) return;
        Schema::create('appointment_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('appointment_id');
            $t->dateTime('at');
            $t->unsignedBigInteger('by_user_id')->nullable();
            $t->string('by_label', 80);
            $t->string('action', 20);
            $t->text('changes')->nullable();
            $t->index(['appointment_id', 'id'], 'appointment_history_appt_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_history');
    }
};
