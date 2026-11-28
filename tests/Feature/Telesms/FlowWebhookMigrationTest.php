<?php

namespace Tests\Feature\Telesms;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Spec 321: the send record of the Webhook step, up and down, additive only (macro_output and macro_output_telesms untouched). */
class FlowWebhookMigrationTest extends TestCase
{
    private const PATH = 'database/migrations/2026_11_29_100000_create_flow_webhook_sends_table.php';

    public function test_s_321_4_4_migration_creates_and_drops_the_send_record_and_touches_no_other_table(): void
    {
        Schema::dropIfExists('flow_webhook_sends');
        Schema::dropIfExists('macro_output');
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->timestamps();
        });
        $before = Schema::getColumnListing('macro_output');

        Artisan::call('migrate', ['--path' => [self::PATH]]);
        $this->assertSame(['id', 'macro_output_id', 'destination', 'state', 'http_code', 'reason', 'flow_id', 'node_id', 'sent_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('flow_webhook_sends'));
        DB::table('flow_webhook_sends')->insert(['macro_output_id' => 7, 'destination' => 'telesms', 'state' => 'sending']);
        $this->assertSame(0, DB::table('flow_webhook_sends')->insertOrIgnore(['macro_output_id' => 7, 'destination' => 'telesms', 'state' => 'sending']));
        $this->assertSame(1, DB::table('flow_webhook_sends')->insertOrIgnore(['macro_output_id' => 7, 'destination' => 'd0a1b2c3d', 'state' => 'sending']));

        Artisan::call('migrate', ['--path' => [self::PATH]]); // a second run does nothing
        Artisan::call('migrate:rollback', ['--path' => [self::PATH]]);
        $this->assertFalse(Schema::hasTable('flow_webhook_sends'));
        $this->assertSame($before, Schema::getColumnListing('macro_output'));
    }
}
