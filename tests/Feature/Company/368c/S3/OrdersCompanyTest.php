<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\CardStatement;
use App\Models\DownloadedMacroOutputLog;
use App\Services\DailyPrimaryItemService;
use App\Services\OrderEncode\ForbeastOrders;
use App\Services\OrderEncode\LiveOrder;
use App\Services\OrderEncode\TelesmsOrders;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c slice 3: card statements (#5), the download log (#28), TeleSMS (#14, #18), the Forbeast pause (#13), the
 * recompute after a live order (#25) and orders of a page with no company (D9).
 */
class OrdersCompanyTest extends SliceS3TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    private function statement(?string $co, string $label): int
    {
        return (int) DB::table('card_statements')->insertGetId(['card_label' => $label, 'bank' => 'rcbc', 'source_kind' => 'pdf', 'status' => 'preview',
            'host_scope' => $co, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_368c_5_card_statements_are_listed_opened_and_written_per_company(): void
    {
        $l = $this->statement(null, 'Card L');
        $i = $this->statement('incepxion', 'Card I');

        $res = $this->actingAs($this->userOf('incepxion'))->get('/ads_manager/payment/reconcile')->assertOk();
        $this->assertSame([$i], $res->viewData('statements')->pluck('id')->all());
        $res = $this->actingAs($this->userOf('likha'))->get('/ads_manager/payment/reconcile')->assertOk();
        $this->assertSame([$l], $res->viewData('statements')->pluck('id')->all());

        $this->actingAs($this->userOf('likha'))->get("/ads_manager/payment/reconcile/{$i}")->assertNotFound();
        $this->actingAs($this->userOf('incepxion'))->get("/ads_manager/payment/reconcile/{$i}")->assertOk();

        $new = $this->as('incepxion', fn () => CardStatement::create(['bank' => 'rcbc', 'source_kind' => 'pdf']));
        $this->assertSame('incepxion', DB::table('card_statements')->where('id', $new->id)->value('host_scope'));
        $new = $this->as('likha', fn () => CardStatement::create(['bank' => 'rcbc', 'source_kind' => 'pdf']));
        $this->assertNull(DB::table('card_statements')->where('id', $new->id)->value('host_scope'));
    }

    public function test_S_368c_28_the_download_log_stores_the_users_company_and_the_timetable_reads_its_own(): void
    {
        $this->order(self::I);
        $this->actingAs($this->userOf('incepxion'))->get('/macro_output/download?date=2026-12-10&PAGE=' . urlencode(self::I));
        $this->assertSame([['incepxion', self::I]], DB::table('downloaded_macro_output_logs')->get(['host_scope', 'page'])->map(fn ($r) => [$r->host_scope, $r->page])->all());

        // A download with an empty page still has a company (open item 28).
        $this->actingAs($this->userOf('incepxion'))->get('/macro_output/download?date=2026-12-10');
        $this->assertSame(['incepxion', 'incepxion'], DB::table('downloaded_macro_output_logs')->pluck('host_scope')->all());

        $excel = fn (string $co) => collect($this->actingAs($this->userOf($co))->get('/encoder/timetable?date_from=2026-12-10&date_to=2026-12-10')->assertOk()
            ->viewData('rows'))->firstWhere('date', '2026-12-10')['excel'];
        $this->assertNull($excel('likha'));
        $this->assertNotNull($excel('incepxion'));
        $this->assertSame([], $this->as('likha', fn () => DownloadedMacroOutputLog::pluck('id')->all()));
    }

    private function telesms(string $page, string $state, string $day): int
    {
        $id = $this->order($page);
        DB::table('macro_output_telesms')->insert(['macro_output_id' => $id, 'state' => $state, 'ts_date' => $day, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_S_368c_18_telesms_stats_count_the_companys_sends_only(): void
    {
        $day = now()->toDateString();
        $this->telesms(self::L, TelesmsOrders::SENT, $day);
        $this->telesms(self::I, TelesmsOrders::SENT, $day);
        $this->telesms(self::I, TelesmsOrders::GAVE_UP, $day);

        $this->assertSame([$day => [TelesmsOrders::SENT => 1]], $this->as('likha', fn () => TelesmsOrders::stats()));
        $i = $this->as('incepxion', fn () => TelesmsOrders::stats());
        ksort($i[$day]);
        $this->assertSame([$day => [TelesmsOrders::GAVE_UP => 1, TelesmsOrders::SENT => 1]], $i);
    }

    public function test_S_368c_14_telesms_recheck_takes_company(): void
    {
        $day = now()->toDateString();
        $this->telesms(self::L, TelesmsOrders::INVALID_PHONE, $day);
        $this->telesms(self::I, TelesmsOrders::INVALID_PHONE, $day);
        $this->telesms(self::I, TelesmsOrders::INVALID_PHONE, $day);

        $this->artisan('telesms:orders-recheck-skipped')->expectsOutputToContain('found 1,')->assertSuccessful();
        $this->artisan('telesms:orders-recheck-skipped --company=incepxion')->expectsOutputToContain('found 2,')->assertSuccessful();
        $this->artisan('telesms:orders-recheck-skipped --company=nobody')->assertFailed();
    }

    public function test_S_368c_13_a_refused_forbeast_key_pauses_only_that_companys_sends(): void
    {
        $this->assertSame('forbeast-orders:paused:gw', ForbeastOrders::pauseKey('gw'));
        $this->assertSame('forbeast-orders:paused:gw', $this->as('likha', fn () => ForbeastOrders::pauseKey('gw')));
        $this->assertSame('forbeast-orders:paused:gw:incepxion', $this->as('incepxion', fn () => ForbeastOrders::pauseKey('gw')));
    }

    public function test_S_368c_25_the_recompute_after_a_live_order_runs_as_the_orders_page_company(): void
    {
        $seen = new \ArrayObject();
        $this->app->instance(DailyPrimaryItemService::class, new class($seen) extends DailyPrimaryItemService {
            public function __construct(private \ArrayObject $seen) {}

            public function recomputeDates(array $dates): array
            {
                $this->seen[] = [Company::current(), $dates];

                return [];
            }
        });
        $after = (new \ReflectionMethod(LiveOrder::class, 'afterImport'))->getClosure(app(LiveOrder::class));

        $after('10:15 10-12-2026', self::I);
        $after('10:15 11-12-2026', self::L);
        $this->as('likha', fn () => $after('10:15 12-12-2026', self::I));
        $after('10:15 13-12-2026', 'Shop Nobody'); // D9: a page with no company recomputes nothing

        $this->assertSame([['incepxion', ['2026-12-10']], ['likha', ['2026-12-11']], ['incepxion', ['2026-12-12']]], $seen->getArrayCopy());
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368c_D9_an_order_of_a_page_with_no_company_is_sent_with_no_companys_key(): void
    {
        $id = $this->order('Shop Nobody');
        DB::table('macro_output_telesms')->insert(['macro_output_id' => $id, 'state' => TelesmsOrders::QUEUED, 'ts_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $res = app(TelesmsOrders::class)->send($id);

        $this->assertSame(TelesmsOrders::NO_COMPANY, $res['reason']);
        $this->assertSame(TelesmsOrders::NO_COMPANY, TelesmsOrders::state($id));
        $this->assertTrue(TelesmsOrders::resendable(TelesmsOrders::NO_COMPANY));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
