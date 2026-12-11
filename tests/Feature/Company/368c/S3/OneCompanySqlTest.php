<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\AddressNote;
use App\Models\CardStatement;
use App\Models\DownloadedMacroOutputLog;
use App\Models\NightRunStep;
use App\Services\NightRunSummary;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\Notes;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c slice 3, "one company changes nothing": with only the server's company (company rows on, no other company
 * active, no page or user naming one) every family of this slice sends today's SQL: no host_scope filter or value, no
 * page list, and the same cache key names.
 */
class OneCompanySqlTest extends SliceS3TestCase
{
    private function assertTodaysSql(array $sql, string $family): void
    {
        $this->assertNotSame([], $sql, $family);
        $text = implode("\n", $sql);
        $this->assertStringNotContainsString('host_scope', $text, $family);
        $this->assertStringNotContainsStringIgnoringCase(' not in ', $text, $family);
        $this->assertStringNotContainsString('1 = 0', $text, $family);
    }

    public function test_S_368c_one_company_keeps_the_sql_of_every_family(): void
    {
        $this->assertTrue(Company::single());
        $this->staffFixed('Shop L');

        // Address notes: the build, the encoder's reads, the screen.
        $this->assertTodaysSql($this->sqlOf(fn () => Artisan::call('order-encode:notes-build', ['--days' => 3])), 'notes build');
        $this->assertSame([null], DB::table('address_notes')->pluck('host_scope')->all());
        $this->assertTodaysSql($this->sqlOf(fn () => (new Notes('likha'))->exact('lahug|cebu|cebu')), 'notes read (order company)');
        $this->assertTodaysSql($this->sqlOf(fn () => (new Notes())->examples('lahug|cebu|cebu')), 'notes examples');
        $this->assertTodaysSql($this->sqlOf(fn () => AddressNote::query()->count()), 'notes screen');

        // Night run: the claim of a step (insert and read back), the summary.
        DB::table('app_settings')->insert(['key' => 'night_macro_import_enabled', 'value' => '1']);
        $this->assertTodaysSql($this->sqlOf(fn () => Artisan::call('night:import', ['kind' => 'macro', 'slot' => '1'])), 'night import');
        $this->assertSame([null], DB::table('night_run_steps')->pluck('host_scope')->all());
        $this->assertTodaysSql($this->sqlOf(fn () => NightRunSummary::build(true)), 'night summary');
        $this->assertTodaysSql($this->sqlOf(fn () => NightRunStep::where('kind', 'astra')->exists()), 'night steps');

        // Card statements and the download log.
        $this->assertTodaysSql($this->sqlOf(fn () => CardStatement::create(['bank' => 'rcbc', 'source_kind' => 'pdf']) && CardStatement::orderByDesc('id')->limit(50)->get()), 'card statements');
        $this->assertTodaysSql($this->sqlOf(fn () => DownloadedMacroOutputLog::create(['timestamp' => '2026-12-10', 'page' => 'Shop L'])
            && Company::table('downloaded_macro_output_logs')->whereIn('timestamp', ['2026-12-10'])->get()), 'download log');

        // TeleSMS stats; the Forbeast pause key keeps its name.
        $this->assertTodaysSql($this->sqlOf(fn () => TelesmsOrders::stats()), 'telesms stats');
        $this->assertSame('forbeast-orders:paused:gw', ForbeastOrders::pauseKey('gw'));
        $this->assertSame('telesms-orders:paused', TelesmsOrders::PAUSE_KEY);

        // The recompute after a live order: the same path as before (no company switch).
        $after = (new \ReflectionMethod(LiveOrder::class, 'afterImport'))->getClosure(app(LiveOrder::class));
        $sql = $this->sqlOf(fn () => $after('10:15 10-12-2026', 'Shop L'));
        $this->assertStringNotContainsString('host_scope', implode("\n", $sql));
        $this->assertStringNotContainsStringIgnoringCase(' not in ', implode("\n", $sql));
    }
}
