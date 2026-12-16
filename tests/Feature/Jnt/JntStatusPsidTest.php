<?php

namespace Tests\Feature\Jnt;

use App\Jobs\ExportJntStatusToGsheet;
use App\Services\Jnt\JntPsids;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';

/**
 * Spec 405 change 1: the Botcake PSID of /jnt/status, its copy and its sheet export is MAX(macro_output.botcake_psid) of
 * the row's waybill, as the old left join to the GROUP BY over every order gave, now looked up for the shown rows only.
 */
class JntStatusPsidTest extends JntCompanyTestCase
{
    private const RANGE = 'date_range=2026-12-01+to+2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        // Likha: two orders on WL1 (MAX wins), one order without a PSID on WL3, none on WL2.
        $this->macro('Shop L', ['waybill' => 'WL1', 'botcake_psid' => '111']);
        $this->macro('Shop L', ['waybill' => 'WL1', 'botcake_psid' => '199']);
        $this->macro('Shop L', ['waybill' => 'WL3', 'botcake_psid' => null]);
        $this->macro('Shop I', ['waybill' => 'WI1', 'botcake_psid' => '222']);
        $this->jnt('Sender L', ['waybill_number' => 'WL1', 'status' => 'In Transit']);
        $this->jnt('Sender L', ['waybill_number' => 'WL2', 'status' => 'Delivered']);
        $this->jnt('Sender L', ['waybill_number' => 'WL3', 'status' => 'In Transit', 'submission_time' => '2026-12-01 11:00:00']);
        $this->jnt('Sender I', ['waybill_number' => 'WI1', 'status' => 'In Transit']);
        $this->jnt('Sender I', ['waybill_number' => 'WI2', 'status' => 'Delivered']);
    }

    /** The old query (before 405): waybill => psid of the company's rows of the day, with the GROUP BY join. */
    private function before(string $co, ?string $status = null): array
    {
        return Company::as($co, function () use ($status) {
            $q = DB::table('from_jnts as j')->leftJoin(DB::raw('(SELECT waybill, MAX(botcake_psid) AS botcake_psid FROM macro_output GROUP BY waybill) mo'),
                'mo.waybill', '=', 'j.waybill_number')
                ->whereBetween('j.submission_time', ['2026-12-01 00:00:00', '2026-12-01 23:59:59'])
                ->when($status !== null, fn ($q) => $q->where('j.status', $status));
            Company::scopeHost($q, 'j.host_scope');

            return $q->orderBy('j.waybill_number')->pluck('mo.botcake_psid', 'j.waybill_number')->all();
        });
    }

    private function psids(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $r) $out[$r->waybill_number] = $r->botcake_psid;
        ksort($out);

        return $out;
    }

    public function test_S_405_1_the_status_page_shows_the_same_psid_as_before_for_each_company(): void
    {
        foreach (['likha' => ['WL1' => '199', 'WL2' => null, 'WL3' => null], 'incepxion' => ['WI1' => '222', 'WI2' => null]] as $co => $want) {
            $this->signIn($co);
            $page = $this->psids($this->get('/jnt/status?' . self::RANGE)->assertOk()->viewData('rows')->items());
            $this->assertSame($want, $page, $co);
            $this->assertSame($this->before($co), $page, $co . ': same as the old join');

            $filtered = $this->psids($this->get('/jnt/status?status=In+Transit&' . self::RANGE)->assertOk()->viewData('rows'));
            $this->assertSame($this->before($co, 'In Transit'), $filtered, $co . ': non-paginated status');
        }
    }

    public function test_S_405_1_the_copy_tsv_carries_the_same_psid_column(): void
    {
        $this->signIn('likha');
        $tsv = (string) $this->get('/jnt/status?copy=1&' . self::RANGE)->assertOk()->getContent();
        $lines = array_map(fn ($l) => explode("\t", $l), explode("\n", $tsv));
        $col = array_search('botcake_psid', $lines[0], true);
        $got = [];
        foreach (array_slice($lines, 1) as $l) $got[$l[1]] = $l[$col];
        ksort($got);
        $this->assertSame(['WL1' => '199', 'WL2' => '', 'WL3' => ''], $got);
        $this->assertStringNotContainsString('WI1', $tsv);
    }

    public function test_S_405_1_the_sheet_export_writes_the_same_psid_for_each_company(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $cells = Company::as($co, function () {
                $job = new ExportJntStatusToGsheet('All', '2026-12-01 to 2026-12-01');

                return $job->sheetRows($job->rowsQuery()->get()->all());
            });
            $got = [];
            foreach ($cells as $c) $got[$c[1]] = $c[10];
            ksort($got);
            $this->assertSame(array_map(fn ($v) => (string) $v, $this->before($co)), $got, $co);
        }
    }

    public function test_S_405_2_macro_output_is_read_only_for_the_shown_waybills(): void
    {
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/status?' . self::RANGE)->assertOk();
        $this->get('/jnt/status?copy=1&' . self::RANGE)->assertOk();
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'macro_output')));

        $this->assertCount(2, $reads, 'one lookup per request, none in the count or row query');
        foreach ($reads as $q) {
            $this->assertStringContainsString('from "macro_output" where "waybill" in (?, ?, ?) group by "waybill"', $q['query']);
            $this->assertEqualsCanonicalizing(['WL1', 'WL2', 'WL3'], $q['bindings']);
        }
    }

    public function test_S_405_2_the_lookup_goes_in_chunks_and_skips_rows_without_a_waybill(): void
    {
        $this->macro('Shop L', ['waybill' => 'C-0', 'botcake_psid' => '500']);
        $this->macro('Shop L', ['waybill' => 'C-' . JntPsids::CHUNK, 'botcake_psid' => '501']);
        $rows = array_map(fn ($i) => (object) ['waybill_number' => 'C-' . $i], range(0, JntPsids::CHUNK));
        $rows[] = (object) ['waybill_number' => null];
        $rows[] = (object) ['waybill_number' => 'C-0']; // a repeated waybill is looked up once

        DB::enableQueryLog();
        JntPsids::attach($rows);

        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame('500', $rows[0]->botcake_psid);
        $this->assertSame('501', $rows[JntPsids::CHUNK]->botcake_psid);
        $this->assertNull($rows[1]->botcake_psid);
        $this->assertNull($rows[JntPsids::CHUNK + 1]->botcake_psid);
        $this->assertSame('500', $rows[JntPsids::CHUNK + 2]->botcake_psid);
    }

    public function test_S_405_1_one_company_shows_the_same_psid(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $this->signIn('likha');
        $page = $this->psids($this->get('/jnt/status?' . self::RANGE)->assertOk()->viewData('rows')->items());
        $this->assertSame($this->before('likha'), $page);
        $this->assertSame('199', $page['WL1']);
    }
}
