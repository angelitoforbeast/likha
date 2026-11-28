<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 321: the record of the Webhook step's posts, one row per order row and destination. The unique pair is the guard that
 * an order is posted at most once on success to each destination; every later write is conditional on the old state. The
 * row keeps the state, the HTTP code, a short cleaned reason and the times, never the body (customer data) or the key.
 * No foreign key and no change to macro_output (FULLTEXT index, no instant ALTER) or to macro_output_telesms.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_webhook_sends')) return;

        Schema::create('flow_webhook_sends', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('macro_output_id');
            $t->string('destination', 20); // telesms (built in) or d<8 hex>
            $t->string('state', 20); // sending, sent, failed, skipped, paused, retry
            $t->unsignedSmallInteger('http_code')->nullable();
            $t->string('reason', 120)->nullable();
            $t->unsignedBigInteger('flow_id')->nullable();
            $t->string('node_id', 20)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->unique(['macro_output_id', 'destination'], 'flow_webhook_sends_row_dest_unique');
            $t->index(['destination', 'state'], 'flow_webhook_sends_dest_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_webhook_sends');
    }
};
