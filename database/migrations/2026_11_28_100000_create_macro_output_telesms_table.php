<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 314, amendment 314-1: ang estado ng padala ng bawat bagong order sa TeleSMS, sa sariling maliit na table. Walang DDL
 * sa macro_output (may FULLTEXT index ito kaya walang instant na ALTER doon, at ang kopya ng table ay haharang sa mga order).
 * Walang foreign key sa macro_output: ang FK ay maglo-lock ng malaking table sa paggawa at sa bawat sulat. Ang ts_date at ang
 * created_at ay kopya mula sa row ng order (ang araw ng order para sa bilang kada araw; ang oras ng pagkagawa para sa 6 oras
 * na retry); ang updated_at ay ang huling palit ng estado (para sa "stuck").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('macro_output_telesms')) return;

        Schema::create('macro_output_telesms', function (Blueprint $t) {
            $t->unsignedBigInteger('macro_output_id')->primary();
            $t->string('state', 191);
            $t->timestamp('sent_at')->nullable();
            $t->date('ts_date')->nullable();
            $t->timestamps();
            $t->index(['ts_date', 'state'], 'macro_output_telesms_day_state_idx');
            $t->index(['state', 'updated_at'], 'macro_output_telesms_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('macro_output_telesms');
    }
};
