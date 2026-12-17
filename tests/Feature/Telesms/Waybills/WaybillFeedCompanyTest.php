<?php

namespace Tests\Feature\Telesms\Waybills;

use App\Services\Jnt\JntRows;
use App\Services\Telesms\WaybillFeed;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/WaybillFeedTestCase.php';

/** S-422.4: one company's rows never go to another company's TeleSMS; a company with no URL or key sends nothing. */
class WaybillFeedCompanyTest extends WaybillFeedTestCase
{
    private const URL_I = 'https://telesms-i.example.test';
    private const KEY_I = 'tsk_test_incepxion_key_0002';

    public function test_S_422_4_each_company_sends_only_its_own_rows_to_its_own_telesms_with_its_own_key(): void
    {
        $this->twoCompanies();
        $this->telesmsOf('incepxion', self::URL_I, self::KEY_I);
        $this->jnt('L-NULL', '2026-12-10 08:00:00');
        $this->jnt('L-BLANK', '2026-12-10 08:00:01', ['host_scope' => '']);
        $this->jnt('L-TAGGED', '2026-12-10 08:00:02', [], 'likha');
        $this->jnt('I-1', '2026-12-10 08:00:00', [], 'incepxion');
        $this->jnt('I-2', '2026-12-10 08:00:03', [], 'incepxion');
        $this->jnt('X-OTHER', '2026-12-10 08:00:04', [], 'thirdco');   // a company not on this server: nobody's
        $this->turnOn('likha');
        $this->turnOn('incepxion');

        $this->sendRun();
        $this->sendRun('incepxion');

        $byHost = [];
        foreach ($this->posts() as $p) {
            $byHost[parse_url($p->url(), PHP_URL_HOST)][] = [$p->header('Authorization')[0], array_column($p->data()['rows'], 'waybill_number')];
        }
        $this->assertSame([
            'telesms.example.test' => [['Bearer ' . self::KEY, ['L-NULL', 'L-BLANK', 'L-TAGGED']]],
            'telesms-i.example.test' => [['Bearer ' . self::KEY_I, ['I-1', 'I-2']]],
        ], $byHost);

        // Each company has its own state rows.
        $this->assertSame(3, $this->state('likha')['sent_today']);
        $this->assertSame(2, $this->state('incepxion')['sent_today']);
    }

    public function test_S_422_4_a_company_with_no_url_or_key_sends_nothing_even_switched_on(): void
    {
        $this->twoCompanies();
        $this->jnt('I-1', '2026-12-10 08:00:00', [], 'incepxion');
        $this->turnOn('incepxion');

        // The server's own TeleSMS (env) is never borrowed by another company.
        $this->assertSame(0, $this->sendRun('incepxion'));
        $this->assertSame([], $this->posts());
        $this->assertFalse(Company::as('incepxion', fn () => WaybillFeed::configured()));
        $this->assertSame(0, (int) $this->state('incepxion')['cursor_id']);
    }

    public function test_S_422_4_the_server_companys_switch_and_cursor_are_never_another_companys(): void
    {
        $this->twoCompanies();
        $this->telesmsOf('incepxion', self::URL_I, self::KEY_I);
        $this->jnt('I-1', '2026-12-10 08:00:00', [], 'incepxion');
        $this->jnt('L-1', '2026-12-11 08:00:00');
        $this->turnOn('likha');
        $this->sendRun();

        $this->assertFalse(Company::as('incepxion', fn () => WaybillFeed::enabled()), 'likha on does not turn incepxion on');
        $this->assertNull($this->state('incepxion')['cursor_at']);
        $this->sendRun('incepxion');
        $this->assertSame(['L-1'], $this->sentWaybills());

        $this->turnOn('incepxion'); // its own start, 60 days back, not likha's cursor
        $this->assertSame('2026-10-18 10:00:00', $this->state('incepxion')['cursor_at']);
        $this->sendRun('incepxion');
        $this->assertSame(['L-1', 'I-1'], $this->sentWaybills());
    }

    public function test_S_422_4_the_feed_reads_exactly_the_rows_the_site_company_scope_gives(): void
    {
        $this->twoCompanies();
        foreach ([null, '', 'likha', 'incepxion', 'thirdco'] as $i => $host) {
            DB::table('from_jnts')->insert(['waybill_number' => 'W' . $i, 'host_scope' => $host, 'created_at' => '2026-12-10 08:00:00', 'updated_at' => '2026-12-10 08:00:0' . $i]);
        }
        foreach (['likha', 'incepxion'] as $co) {
            $site = Company::as($co, fn () => JntRows::scope(DB::table('from_jnts'))->orderBy('id')->pluck('waybill_number')->all());
            $feed = Company::as($co, fn () => array_column(app(WaybillFeed::class)->read('2026-01-01 00:00:00', 0, '2026-12-17 00:00:00', 500), 'waybill_number'));
            $this->assertSame($site, $feed, $co);
        }
    }
}
