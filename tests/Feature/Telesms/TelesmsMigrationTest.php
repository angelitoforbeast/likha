<?php

namespace Tests\Feature\Telesms;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Spec 314, amendment 314-1: ang table ng padala sa TeleSMS, pataas at pababa, nang walang galaw sa macro_output. */
class TelesmsMigrationTest extends TestCase
{
    private const PATH = 'database/migrations/2026_11_28_100000_create_macro_output_telesms_table.php';

    public function test_migration_creates_and_drops_the_side_table_and_never_touches_macro_output(): void
    {
        Schema::dropIfExists('macro_output_telesms');
        Schema::dropIfExists('macro_output');
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->timestamps();
        });
        $before = Schema::getColumnListing('macro_output');

        Artisan::call('migrate', ['--path' => [self::PATH]]);
        $this->assertSame(['macro_output_id', 'state', 'sent_at', 'ts_date', 'created_at', 'updated_at'], Schema::getColumnListing('macro_output_telesms'));
        $this->assertSame($before, Schema::getColumnListing('macro_output'));
        DB::table('macro_output_telesms')->insert(['macro_output_id' => 7, 'state' => 'queued']);
        $this->assertSame(0, DB::table('macro_output_telesms')->insertOrIgnore(['macro_output_id' => 7, 'state' => 'queued'])); // ang primary key ang bantay
        $this->assertSame(['macro_output_telesms_day_state_idx', 'macro_output_telesms_state_idx'], collect(Schema::getIndexes('macro_output_telesms'))->pluck('name')->reject(fn ($n) => $n === 'primary')->sort()->values()->all());

        Artisan::call('migrate', ['--path' => [self::PATH]]); // ikalawang takbo: walang ginagawa
        Artisan::call('migrate:rollback', ['--path' => [self::PATH]]);
        $this->assertFalse(Schema::hasTable('macro_output_telesms'));
        $this->assertSame($before, Schema::getColumnListing('macro_output'));
    }
}
