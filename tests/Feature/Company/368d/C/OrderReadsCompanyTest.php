<?php

namespace Tests\Feature\Company\Slice368dC;

require_once __DIR__ . '/SliceCTestCase.php';

use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368d slice C, item 4: the order reads by page name go through OrderPages::scope, so an order follows its
 * macro_output_pages row (the company stamped when it was saved) and only an order with no row falls back to the page
 * name. Two companies: "TELE Ana" is a channel order (no Facebook page) taken by incepxion, stamped incepxion; on the
 * base no screen showed it to anyone (its name is no company's page). One screen per family: orders, encoder, J&T,
 * print, reports, and the id checks.
 */
class OrderReadsCompanyTest extends SliceCTestCase
{
    private int $l;
    private int $i;
    private int $tele;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Schema::table('macro_output', function (\Illuminate\Database\Schema\Blueprint $t) {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('macro_output', 'all_user_input')) $t->text('all_user_input')->nullable();
        });
        $this->twoCompanies();
        $this->mysqlFunctions();
    }

    /**
     * The three orders of 2026-12-01: Shop L (likha), Shop I (incepxion) and the channel order TELE Ana stamped incepxion,
     * each with a booked shipment. $tsDate: the encoder screens read ts_date as a DATE, the J&T screens as a DATETIME.
     */
    private function orders(string $tsDate): void
    {
        $this->l = $this->macro('Shop L', ['ts_date' => $tsDate]);
        $this->i = $this->macro('Shop I', ['ts_date' => $tsDate]);
        $this->tele = $this->macro('TELE Ana', ['ts_date' => $tsDate]);
        $this->stamp($this->tele, 'incepxion');
        foreach ([$this->l => 'L', $this->i => 'I', $this->tele => 'T'] as $id => $x) {
            DB::table('jnt_shipments')->insert(['macro_output_id' => $id, 'txlogisticid' => 'TX' . $x, 'mailno' => 'M' . $x,
                'success' => 1, 'created_at' => '2026-12-01 11:00:00', 'updated_at' => now()]);
        }
    }

    private function ids($rows): array
    {
        $ids = collect($rows)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();

        return $ids;
    }

    public function test_S_368d_C4_orders_screens_follow_the_orders_row(): void
    {
        $this->orders('2026-12-01');
        $this->signIn('incepxion');
        $res = $this->get('/encoder/checker_1?date=2026-12-01')->assertOk();
        $this->assertSame([$this->i, $this->tele], $this->ids($res->viewData('records')->items()));
        $this->assertSame([$this->i, $this->tele], $this->ids($this->get('/macro/gsheet/index')->assertOk()->viewData('records')->items()));

        $this->signIn('likha');
        $this->assertSame([$this->l], $this->ids($this->get('/encoder/checker_1?date=2026-12-01')->assertOk()->viewData('records')->items()));
        $this->assertSame([$this->l], $this->ids($this->get('/macro/gsheet/index')->assertOk()->viewData('records')->items()));
    }

    public function test_S_368d_C4_encoder_and_report_screens_count_the_orders_row(): void
    {
        $this->orders('2026-12-01');
        $this->signIn('incepxion');
        $data = $this->get('/encoder/pending-rate?start_date=2026-12-01&end_date=2026-12-01')->assertOk()->viewData('data');
        $this->assertSame(2, (int) $data->sum('total'));
        $this->postJson('/macro/export/count', ['table' => 'macro_output'])->assertOk()->assertJson(['count' => 2]);
        $this->assertSame(2, (int) $this->get('/orders/tally')->assertOk()->viewData('totals')['macro_output']);

        $this->signIn('likha');
        $this->assertSame(1, (int) $this->get('/encoder/pending-rate?start_date=2026-12-01&end_date=2026-12-01')->assertOk()->viewData('data')->sum('total'));
        $this->postJson('/macro/export/count', ['table' => 'macro_output'])->assertOk()->assertJson(['count' => 1]);
    }

    public function test_S_368d_C4_jnt_and_print_screens_follow_the_orders_row(): void
    {
        $this->orders('2026-12-01 10:00:00');
        $this->signIn('incepxion');
        $rows = $this->get('/jnt/orders?date=2026-12-01')->assertOk()->viewData('rows');
        $this->assertSame(['Shop I', 'TELE Ana'], collect($rows->items())->pluck('page')->sort()->values()->all());
        $this->assertSame(['Shop I', 'TELE Ana'], collect($this->get('/jnt/waybills/print?date=2026-12-01')->assertOk()->viewData('pages'))->sort()->values()->all());
        $this->assertSame(['MI', 'MT'], collect($this->get('/jnt/shipments')->assertOk()->viewData('shipments')->items())->pluck('mailno')->sort()->values()->all());

        // The page filters take the company's own channel names (they are in its page lists now), never another's page.
        \App\Services\OrderEncode\OrderChannels::set('tele,rid', 'incepxion');
        $this->get('/jnt/waybills/print?date=2026-12-01&filter_by=page&filter_value=TELE%20Ana')->assertOk();
        $this->assertSame(['TELE Ana'], collect($this->get('/jnt/orders?date=2026-12-01&page=TELE%20Ana')->assertOk()->viewData('rows')->items())->pluck('page')->all());
        $this->get('/jnt/orders?date=2026-12-01&page=Shop%20L')->assertNotFound();

        $this->signIn('likha');
        $this->assertSame(['Shop L'], collect($this->get('/jnt/orders?date=2026-12-01')->assertOk()->viewData('rows')->items())->pluck('page')->all());
        $this->get('/jnt/waybills/print?date=2026-12-01&filter_by=page&filter_value=Shop%20I')->assertNotFound();
        // "tele" is likha's channel too (its seeded list): the filter opens, and shows none of incepxion's TELE Ana orders.
        $this->assertSame([], collect($this->get('/jnt/orders?date=2026-12-01&page=TELE%20Ana')->assertOk()->viewData('rows')->items())->all());
        $this->assertSame(['ML'], collect($this->get('/jnt/shipments')->assertOk()->viewData('shipments')->items())->pluck('mailno')->all());
    }

    /** The id checks: an order is its row's company's, else its page's (OrderPages::ensure / companyOf). */
    public function test_S_368d_C4_an_orders_own_company_opens_it_and_no_other(): void
    {
        $this->orders('2026-12-01');
        $field = fn (int $id, string $f, string $v) => $this->postJson('/encoder/checker_1/update-field', ['id' => $id, 'field' => $f, 'value' => $v]);
        $this->signIn('likha');
        $field($this->tele, 'FULL NAME', 'X')->assertNotFound();
        $this->getJson("/encoder/checker_1/ai-checker/row-state/{$this->tele}")->assertNotFound();
        $this->assertSame(200, $field($this->l, 'FULL NAME', 'Ana L')->status());

        $this->signIn('incepxion');
        $this->assertSame(200, $field($this->tele, 'FULL NAME', 'Ana T')->status());
        $this->getJson("/encoder/checker_1/ai-checker/row-state/{$this->tele}")->assertOk();
        $field($this->l, 'FULL NAME', 'Y')->assertNotFound();
        $field($this->tele, 'PAGE', 'Shop L')->assertNotFound(); // never onto another company's page
        $this->assertSame(['Ana L', 'Ana T'], DB::table('macro_output')->whereIn('id', [$this->l, $this->tele])->orderBy('id')->pluck('FULL NAME')->all());
    }

    /** A row may be set to the company's own channel name (D11), never to another company's page. */
    public function test_S_368d_C4_a_row_moves_only_to_the_companys_page_or_channel(): void
    {
        \App\Services\OrderEncode\OrderChannels::set('tele,rid,ff,manual', 'incepxion');
        $this->signIn('incepxion');
        $this->assertSame([], $this->notFound(fn () => OrderPages::ensurePageName('Shop I')));
        $this->assertSame([], $this->notFound(fn () => OrderPages::ensurePageName('ff Ana')));
        $this->assertSame(['404'], $this->notFound(fn () => OrderPages::ensurePageName('Shop L')));
        $this->assertSame(['404'], $this->notFound(fn () => OrderPages::ensurePageName('Unknown Page')));
    }

    /** "Delete all" of the macro list deletes the company's orders and their rows only. */
    public function test_S_368d_C4_delete_all_keeps_the_other_companys_orders(): void
    {
        $this->orders('2026-12-01');
        $this->signIn('incepxion');
        $this->delete('/macro/gsheet/delete-all')->assertRedirect();
        $this->assertSame([$this->l], DB::table('macro_output')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table(OrderPages::TABLE)->count());
    }

    /** Before the side table exists (code live before `migrate`), the reads keep today's page-name rule, never an error. */
    public function test_S_368d_C4_without_the_side_table_the_reads_use_the_page_name_rule(): void
    {
        \Illuminate\Support\Facades\Schema::drop(OrderPages::TABLE);
        OrderPages::flush();
        $a = OrderPages::scope(DB::table('macro_output'), 'PAGE', 'incepxion');
        $b = Company::scope(DB::table('macro_output'), 'PAGE', 'incepxion');
        $this->assertSame([$b->toSql(), $b->getBindings()], [$a->toSql(), $a->getBindings()]);
        $this->assertSame('incepxion', OrderPages::companyOf(5, 'Shop I'));
        $this->signIn('incepxion');
        $this->get('/encoder/pending-rate?start_date=2026-12-01&end_date=2026-12-01')->assertOk();
    }

    private function notFound(callable $fn): array
    {
        try {
            $fn();
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
            return ['404'];
        }

        return [];
    }
}
