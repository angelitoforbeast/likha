<?php

namespace Tests\Feature\Company\S368g;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368g: with one company on the server `company:tag-own` (dry run, a full run, a run from an id) and
 * `company:activate` of the server's own company or of an unknown one send the statements (SQL and bindings) and print
 * the lines they did before 368g (fixture recorded on 21f40950). G3's walk runs only when another company is about to
 * be activated, and G4's per-name check only with more than one company on the server.
 */
class OneCompanyCommandSqlTest extends SliceCTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-command-sql.json';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CompanyOwnTags::$pauseMs = 200;
        parent::tearDown();
    }

    public function test_368g_one_company_tag_own_and_activate_send_the_base_sql(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'Asia/Manila'));
        CompanyOwnTags::$pauseMs = 0;
        config(['company.default' => 'likha', 'company.rows' => true]);
        Company::flush();
        $first = $this->macro('Shop L');
        $this->macro('TELE 1');
        $this->macro('FF');
        $this->assertTrue(Company::single());

        $steps = [
            'tag_own_dry' => ['company:tag-own', ['--dry-run' => true]],
            'tag_own_from_id' => ['company:tag-own', ['--from-id' => $first]],
            'tag_own' => ['company:tag-own', []],
            'activate_own' => ['company:activate', ['company' => 'likha']],
            'activate_unknown' => ['company:activate', ['company' => 'nosuch']],
        ];
        $out = [];
        foreach ($steps as $name => [$command, $args]) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $code = Artisan::call($command, $args);
            } finally {
                DB::disableQueryLog();
            }
            $out[$name] = [
                'code' => $code,
                'output' => str_replace("\r\n", "\n", Artisan::output()),
                // Schema reads are left out: some classes cache them per process, so they follow the test order.
                'sql' => array_map(fn ($l) => [$l['query'], array_map(fn ($b) => is_object($b) ? (string) $b : $b, $l['bindings'])], array_values(array_filter(DB::getQueryLog(), fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master/', $l['query'])))),
            ];
            Company::flush();
        }

        if (getenv('S368G_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        // Spec 368h item 7, the one accepted change with one company: tag-own --from-id, with names left to tag, now reads
        // once whether an order up to that id has another company's macro_output_pages row (CompanyOwnTags::foreignRowUpTo,
        // a primary-key range EXISTS). It is taken out here, exactly once, and everything else must equal the base.
        $extra = fn (array $l) => str_contains($l[0], '"macro_output_pages" where "macro_output_id" <= ?');
        $this->assertCount(1, array_filter($out['tag_own_from_id']['sql'], $extra));
        $out['tag_own_from_id']['sql'] = array_values(array_filter($out['tag_own_from_id']['sql'], fn ($l) => !$extra($l)));
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }
}
