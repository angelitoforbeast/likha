<?php

namespace Tests\Feature\Company\Slice368bD;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/JntCompanyTestCase.php';

/** 368b slice D: the from_jnts screens (dashboard, status summary, RTS, JNT upload/update) keep to the user's company. */
class FromJntScreensTest extends JntCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $logs = json_encode([['batch_at' => '2026-12-01 12:00:00', 'from' => 'In Transit', 'to' => 'For Return']]);
        $this->jnt('Sender L', ['waybill_number' => 'WBL1', 'status' => 'Delivered', 'signingtime' => '2026-12-01 15:00:00', 'status_logs' => $logs]);
        $this->jnt('Sender I', ['waybill_number' => 'WBI1', 'status' => 'Delivered', 'signingtime' => '2026-12-01 15:00:00', 'status_logs' => $logs]);
        $this->jnt('sender i ', ['waybill_number' => 'WBI2', 'status' => 'In Transit']); // spelling differs: still Shop I's
        $this->jnt('Nobody', ['waybill_number' => 'WBN1']);                              // unmapped sender, NULL host_scope: the server's company (368c amendment 1)
    }

    private function senders($rows): array
    {
        $out = collect($rows)->map(fn ($r) => trim((string) data_get($r, 'sender')))->unique()->sort()->values()->all();

        return $out;
    }

    public function test_S_368b_1_the_dashboard_lists_only_the_users_company_rows(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/dashboard')->assertOk();
        $this->assertSame(['Sender I', 'sender i'], $this->senders($r->viewData('data')->items()));
        $this->assertSame(['Sender I', 'sender i '], $r->viewData('filterOptions')['sender']);

        $this->signIn('likha');
        $r = $this->get('/jnt/dashboard')->assertOk();
        // Spec 368c amendment 1: a J&T row's company is its host_scope (NULL = the server's own), not its sender mapping; an
        // unmapped sender is only listed on the owner's No company page as a reminder.
        $this->assertSame(['Nobody', 'Sender L'], $this->senders($r->viewData('data')->items()));
    }

    public function test_S_368b_1_status_summary_and_its_details_count_only_the_users_company(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt/status-summary?date=2026-12-01')->assertOk();
        $this->assertSame(['Sender I'], collect($r->viewData('rtsRows'))->pluck('sender')->unique()->values()->all());
        $this->assertSame(1, $r->viewData('totals')['delivered']);
        $this->assertSame(1, $r->viewData('totals')['for_return']);

        $d = $this->get('/jnt/status-summary/details?date=2026-12-01&metric=delivered&batch_at=2026-12-01+12:00:00'
            . '&range_start=2026-12-01+00:00:00&range_end=2026-12-01+23:59:59')->assertOk();
        $this->assertSame(['WBI1'], array_column($d->viewData('items'), 'waybill'));
        $d = $this->get('/jnt/status-summary/details?date=2026-12-01&metric=for_return&batch_at=2026-12-01+12:00:00')->assertOk();
        $this->assertSame(['WBI1'], array_column($d->viewData('items'), 'waybill'));

        // Another company's sender named in the URL: nothing.
        $x = $this->get('/jnt/status-summary/rts-details?date=2026-12-01&metric=delivered&rts_group=sender&grp=Sender+L')->assertOk();
        $this->assertSame([], $x->viewData('items'));
        $x = $this->get('/jnt/status-summary/rts-details?date=2026-12-01&metric=for_return&rts_group=sender&grp=Sender+L')->assertOk();
        $this->assertSame([], $x->viewData('items'));
        $x = $this->get('/jnt/status-summary/rts-details?date=2026-12-01&metric=for_return&rts_group=sender&grp=Sender+I')->assertOk();
        $this->assertSame(['WBI1'], array_column($x->viewData('items'), 'waybill'));
    }

    public function test_S_368b_1_the_rts_page_groups_only_the_users_company_rows(): void
    {
        $this->signIn('incepxion');
        $r = $this->get('/jnt_rts?from=2026-12-01&to=2026-12-01')->assertOk();
        $this->assertSame(['Sender I', 'sender i'], collect($r->viewData('results'))->pluck('sender')->sort()->values()->all());
        $this->assertSame(2, $r->viewData('full')['total']);
        $this->assertSame(['Item Sender I', 'Item sender i '], $r->viewData('itemOptions'));
    }

    public function test_S_368b_2_an_upload_never_writes_another_companys_rows(): void
    {
        $this->signIn('incepxion');
        $rows = [
            ['Waybill Number' => 'WBL1', 'Sender' => 'Sender L', 'Status' => 'Returned'],  // likha's row: untouched
            ['Waybill Number' => 'WBI2', 'Sender' => 'Sender I', 'Status' => 'Delivering'], // own row: updated
            ['Waybill Number' => 'WBL9', 'Sender' => 'Sender L', 'Status' => 'In Transit'], // new row: the uploader's (368c amendment 1)
            ['Waybill Number' => 'WBI9', 'Sender' => 'Sender I', 'Status' => 'In Transit'], // own new row: inserted
        ];
        $this->post('/jnt_update', ['jsonData' => json_encode($rows)])->assertRedirect();
        $this->assertSame('Delivered', DB::table('from_jnts')->where('waybill_number', 'WBL1')->value('status'));
        $this->assertSame('Delivering', DB::table('from_jnts')->where('waybill_number', 'WBI2')->value('status'));
        // Spec 368c amendment 1: a new row is the uploader's company's, whatever its shop name.
        $this->assertSame('incepxion', DB::table('from_jnts')->where('waybill_number', 'WBL9')->value('host_scope'));
        $this->assertSame('incepxion', DB::table('from_jnts')->where('waybill_number', 'WBI9')->value('host_scope'));

        $this->post('/from_jnt', ['jsonData' => json_encode([
            ['Waybill Number' => 'WBL8', 'Sender' => 'Sender L'], ['Waybill Number' => 'WBI8', 'Sender' => 'Sender I'],
        ])])->assertRedirect();
        $this->assertSame('incepxion', DB::table('from_jnts')->where('waybill_number', 'WBL8')->value('host_scope'));
        $this->assertSame('incepxion', DB::table('from_jnts')->where('waybill_number', 'WBI8')->value('host_scope'));
    }

    public function test_S_368b_4_one_company_adds_no_sql(): void
    {
        config(['company.rows' => false]);
        \App\Support\Company::flush();
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/jnt/dashboard')->assertOk();
        $this->get('/jnt/status-summary?date=2026-12-01')->assertOk();
        $this->get('/jnt_rts?from=2026-12-01&to=2026-12-01')->assertOk();
        $this->post('/jnt_update', ['jsonData' => json_encode([['Waybill Number' => 'WBI2', 'Sender' => 'Sender I', 'Status' => 'Delivering']])]);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('LOWER(TRIM(COALESCE(', $sql);
        $this->assertStringNotContainsString('page_sender_mappings', $sql);
        $this->assertSame('Delivering', DB::table('from_jnts')->where('waybill_number', 'WBI2')->value('status'));
    }
}
