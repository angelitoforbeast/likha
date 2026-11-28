<?php

namespace Tests\Feature\Telesms;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Spec 314: ang dalawang column ng padala sa TeleSMS sa macro_output, pataas at pababa. */
class TelesmsMigrationTest extends TestCase
{
    private const PATH = 'database/migrations/2026_11_28_100000_add_telesms_to_macro_output.php';

    public function test_migration_adds_and_drops_the_two_nullable_columns(): void
    {
        Schema::dropIfExists('macro_output');
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->timestamps();
        });

        Artisan::call('migrate', ['--path' => [self::PATH]]);
        $this->assertTrue(Schema::hasColumn('macro_output', 'telesms_state'));
        $this->assertTrue(Schema::hasColumn('macro_output', 'telesms_sent_at'));
        // nullable: ang lumang insert (walang telesms_*) ay pumapasok pa rin
        \Illuminate\Support\Facades\DB::table('macro_output')->insert(['PAGE' => 'P']);
        $this->assertNull(\Illuminate\Support\Facades\DB::table('macro_output')->value('telesms_state'));

        // ang ikalawang takbo (naroon na ang mga column) ay walang ginagawa at hindi pumapalya
        Artisan::call('migrate:rollback', ['--path' => [self::PATH]]);
        $this->assertFalse(Schema::hasColumn('macro_output', 'telesms_state'));
        $this->assertFalse(Schema::hasColumn('macro_output', 'telesms_sent_at'));
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('macro_output')->count());
    }

    public function test_migration_skips_a_missing_table(): void
    {
        Schema::dropIfExists('macro_output');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => [self::PATH]]));
        $this->assertFalse(Schema::hasTable('macro_output'));
    }
}
