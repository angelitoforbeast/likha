<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 327: ang estado ng Purchase event ng bawat bagong order ng chat, sa sariling maliit na table (gaya ng
 * macro_output_telesms): isang row kada order, walang DDL at walang foreign key sa macro_output. Walang datos ng customer:
 * ang PSID ay binabasa mula sa row ng order sa oras ng padala.
 * Ang event_time at next_at ay Unix seconds, kaya walang kinalaman ang time zone ng database. Ang value ay text (eksaktong
 * decimal). Ang target ay hash ng order_ref, page id at address ng unang tawag.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('macro_output_purchase_events')) return;

        Schema::create('macro_output_purchase_events', function (Blueprint $t) {
            $t->unsignedBigInteger('macro_output_id')->primary();
            $t->string('page_id', 32);
            $t->string('value', 12)->nullable();
            $t->unsignedInteger('event_time');
            $t->string('state', 20);
            $t->unsignedInteger('next_at')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('target', 16)->nullable();
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->string('error_code', 40)->nullable();
            $t->unsignedInteger('meta_code')->nullable();
            $t->unsignedInteger('meta_subcode')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            // Ang sweep: ang mga oras na, at ang mga page na may naghihintay (pinakaluma muna).
            $t->index(['state', 'next_at'], 'macro_output_purchase_due_idx');
            $t->index(['state', 'page_id', 'macro_output_id'], 'macro_output_purchase_page_idx');
            // Ang panel: ang mga bilang at ang mga problema, mula sa index lang.
            $t->index(['state', 'event_time', 'page_id', 'error_code'], 'macro_output_purchase_panel_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('macro_output_purchase_events');
    }
};
