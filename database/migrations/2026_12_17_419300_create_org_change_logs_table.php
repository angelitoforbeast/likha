<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419 amendment 3: the org chart and role history, append-only. No existing log table fits (the others are per
 * feature: item edits, checklists, page-day actions), so one small table: who, when, which company, what, before and
 * after, and the boxes above the changed box (`path`, so a branch editor sees only their branch's history).
 * Rerun-safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('org_change_logs')) return;
        Schema::create('org_change_logs', function (Blueprint $t) {
            $t->id();
            $t->string('company', 64);
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_name', 255)->nullable();
            $t->string('kind', 20);
            $t->string('action', 40);
            $t->string('box_id', 12)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('subject', 255)->nullable();
            $t->text('before')->nullable();
            $t->text('after')->nullable();
            $t->text('path')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['company', 'id'], 'org_change_logs_company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_change_logs');
    }
};
