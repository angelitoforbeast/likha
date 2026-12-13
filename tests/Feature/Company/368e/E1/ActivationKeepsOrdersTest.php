<?php

namespace Tests\Feature\Company\S368e\E1;

require_once dirname(__DIR__, 2) . '/368d/C/SliceCTestCase.php';

use App\Jobs\CreateJntOrder;
use App\Models\BotcakeMessage;
use App\Models\CancelDetector;
use App\Models\GsheetGroup;
use App\Models\User;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368e item 1 (E1): everything on the server before a second company is activated is the server's company's.
 * company:tag-own also writes a macro_output_pages row (the server's company) for every order that has none, tags the
 * page names of page settings in every state and of the cancel detector / conversation tracker rows; company:activate
 * refuses while server-company orders without a row remain. The review's end-to-end proof (368d review 2): after tag-own
 * and the activation the server company keeps every order, send, mapping and sheet row, and its old TELE order books.
 */
class ActivationKeepsOrdersTest extends SliceCTestCase
{
    private array $o = [];
    private User $ceo;
    private User $staff;
    private User $iCeo;

    protected function setUp(): void
    {
        parent::setUp();
        if (property_exists(CompanyOwnTags::class, 'pauseMs')) CompanyOwnTags::$pauseMs = 0; // (absent before 368e: the proof runs on the base too)
        $now = ['created_at' => now(), 'updated_at' => now()];
        // The server today: an active page with no company row; an old page with only an inactive row.
        DB::table('page_settings')->insert(['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1001', 'active' => true] + $now);
        DB::table('page_settings')->insert(['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok-l', 'active' => true] + $now);
        DB::table('page_settings')->insert(['page_name' => 'Old Shop', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1009', 'active' => false] + $now);
        $this->ceo = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => Hash::make('x')]);
        $this->ceo->employeeProfile()->update(['role' => 'CEO']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@example.test', 'password' => Hash::make('x')]);
        // The second company moved in (372), inactive.
        DB::table('page_settings')->insert(['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2001', 'active' => true] + $now);
        DB::table('page_settings')->insert(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true] + $now);
        $this->iCeo = User::create(['name' => 'I CEO', 'email' => 'iceo@example.test', 'password' => Hash::make('x')]);
        $this->iCeo->employeeProfile()->update(['role' => 'CEO']);
        DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $this->iCeo->id, 'value' => 'incepxion']);
        Company::flush();

        // Orders. A row = its macro_output_pages row; no row = made before 368c-5.
        $this->o['L_row'] = $this->macro('Shop L');
        $this->stamp($this->o['L_row'], 'likha', '1001');
        $this->o['L_old'] = $this->macro('Shop L');
        $this->o['TELE_old'] = $this->macro('TELE SALES 1');
        $this->o['TELE_row'] = $this->macro('TELE SALES 2');
        $this->stamp($this->o['TELE_row'], 'likha');
        $this->o['OLD_old'] = $this->macro('Old Shop');
        $this->o['I_row'] = $this->macro('Shop I');
        $this->stamp($this->o['I_row'], 'incepxion', '2001');
        // Sends, J&T mappings, J&T rows, sheet rows: the server's, written before 368d (NULL host / page name).
        BotcakeMessage::create(['page_name' => 'Shop L', 'waybill' => 'WB1', 'kind' => 'in_transit', 'day' => 1, 'psid' => 'p1', 'text' => 'Hi', 'status' => 'ready', 'is_test' => false, 'dedupe_key' => 'WB1|in_transit|1']);
        DB::table('page_sender_mappings')->insert(['PAGE' => 'Shop L', 'SENDER_NAME' => 'Sender L'] + $now);
        DB::table('page_sender_mappings')->insert(['PAGE' => 'TELE SALES 1', 'SENDER_NAME' => 'TELE SENDER'] + $now);
        $acct = \App\Models\JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'E', 'customerid' => 'C']);
        DB::table('page_jnt_mappings')->insert(['page' => 'Shop L', 'jnt_account_id' => $acct->id] + $now);
        DB::table('from_jnts')->insert(['waybill_number' => 'WBL1', 'sender' => 'Sender L', 'status' => 'In Transit', 'cod' => '1', 'submission_time' => '2026-12-01 10:00:00'] + $now);
        DB::table('cancel_detectors')->insert(['page_name' => 'Shop L', 'name' => 'Ana'] + $now);
        DB::table('cancel_detectors')->insert(['page_name' => 'TELE SALES 1', 'name' => 'Ben'] + $now);
        DB::table('gsheet_groups')->insert(['name' => 'G1'] + $this->gsheetCols() + $now);
        Company::flush();
        OrderPages::flush();
    }

    protected function tearDown(): void
    {
        if (property_exists(CompanyOwnTags::class, 'pauseMs')) CompanyOwnTags::$pauseMs = 200;
        parent::tearDown();
    }

    /** A fake J&T that books every order and records the account (eccompanyid) of each booking. */
    private function fakeJnt(): \ArrayObject
    {
        $seen = new \ArrayObject();
        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory());
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['jnt.test/*' => function (\Illuminate\Http\Client\Request $req) use ($seen) {
            $li = json_decode($req->data()['logistics_interface'] ?? '{}', true) ?: [];
            $seen[] = (string) ($req->data()['eccompanyid'] ?? '');
            $tx = (string) ($li['txlogisticid'] ?? '');

            return \Illuminate\Support\Facades\Http::response(['responseitems' => [['success' => 'true', 'txlogisticid' => $tx, 'mailno' => '7' . substr($tx, -8)]]]);
        }]);
        config(['jnt.base_url' => 'https://jnt.test',
            'jnt.credentials' => ['eccompanyid' => 'EC-L', 'customerid' => 'CU-L', 'secret' => 'secret-l', 'api_key' => null]]);
        \App\Support\CompanyConfig::reset(); // the server's config as set here (an earlier switch kept the one before)
        DB::table('sender_addresses')->insert(['jnt_sender_phone' => '09110000001', 'jnt_sender_prov' => 'CEBU', 'jnt_sender_city' => 'CEBU CITY',
            'jnt_sender_area' => 'LAHUG', 'jnt_sender_address' => 'L warehouse', 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();

        return $seen;
    }

    private function gsheetCols(): array
    {
        $cols = \Illuminate\Support\Facades\Schema::getColumnListing('gsheet_groups');
        $out = [];
        foreach (['sheet_url' => 'u', 'spreadsheet_id' => 's', 'sheet_id' => 's'] as $c => $v) if (in_array($c, $cols, true)) $out[$c] = $v;

        return $out;
    }

    private function snapshot(string $co): array
    {
        return Company::as($co, fn () => [
            'orders' => OrderPages::scope(DB::table('macro_output'), 'PAGE')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'sends' => Company::scope(BotcakeMessage::query(), 'page_name')->count(),
            'sender_maps' => Company::table('page_sender_mappings')->pluck('PAGE')->all(),
            'jnt_maps' => \App\Models\PageJntMapping::query()->pluck('page')->all(),
            'from_jnts' => Company::scopeHost(DB::table('from_jnts'))->count(),
            'cancel_rows' => CancelDetector::query()->orderBy('id')->pluck('page_name')->all(),
            'gsheet_groups' => GsheetGroup::query()->count(),
        ]);
    }

    /** The review's proof (368d review 2, ActivationEndToEndTest): failed before (likha lost its old orders). */
    public function test_368e_1_after_tag_own_and_activation_the_server_company_keeps_everything(): void
    {
        $before = $this->snapshot('likha');
        $own = [$this->o['L_row'], $this->o['L_old'], $this->o['TELE_old'], $this->o['TELE_row'], $this->o['OLD_old']];
        $this->assertSame($own, $before['orders'], 'one company: every order but the moved-in one');

        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain('company:tag-own')->assertExitCode(1);
        $this->assertFalse(Company::isActive('incepxion'));
        $this->artisan('company:tag-own')->assertExitCode(0);
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
        Company::flush();
        OrderPages::flush();
        $this->assertTrue(Company::isActive('incepxion'));

        $after = $this->snapshot('likha');
        $other = $this->snapshot('incepxion');
        $this->assertSame($before, $after, 'the server company lost data on activation');
        $this->assertSame($own, $after['orders']);
        // The second company sees nothing of the server's.
        $this->assertSame([$this->o['I_row']], $other['orders']);
        $this->assertSame(0, $other['sends']);
        $this->assertSame([], $other['sender_maps']);
        $this->assertSame([], $other['jnt_maps']);
        $this->assertSame(0, $other['from_jnts']);
        $this->assertSame([], $other['cancel_rows']);
        $this->assertSame(0, $other['gsheet_groups']);
        // Pages in every state and the sheet page names are the server's; users too.
        $this->assertSame('likha', Company::ofPage('Shop L'));
        $this->assertSame('likha', Company::ofPage('Old Shop'));
        $this->assertSame('likha', Company::ofPage('TELE SALES 1'));
        $this->assertSame('incepxion', Company::ofPage('Shop I'));
        $this->assertSame(['likha', 'likha', 'incepxion'], [Company::ofUser($this->ceo), Company::ofUser($this->staff), Company::ofUser($this->iCeo)]);

        // The server's old TELE order (no row before tag-own) books as the server's company: no "no company" wait.
        $this->assertSame('likha', OrderPages::companyOf($this->o['TELE_old'], 'TELE SALES 1'));
        $seen = $this->fakeJnt();
        $sid = (int) DB::table('jnt_shipments')->insertGetId(['macro_output_id' => $this->o['TELE_old'], 'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]);
        (new CreateJntOrder($sid))->handle();
        $this->assertSame(['EC-L'], $seen->getArrayCopy(), 'booked once, with the server company\'s J&T account');
        $this->assertNotSame(CreateJntOrder::NO_COMPANY_REASON, DB::table('jnt_shipments')->where('id', $sid)->value('reason'));
    }

    /** The review's proof (368d review 2, Review2HelpersLeakTest): channel and retired-page orders left the server company. */
    public function test_368e_1_old_channel_and_retired_page_orders_stay_with_the_server_company(): void
    {
        $ff = $this->macro('FF');
        $retired = $this->macro('Gone Page'); // no page settings at all
        $ids = fn (string $co) => Company::as($co, fn () => OrderPages::scope(DB::table('macro_output'), 'PAGE')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
        $all = [$this->o['L_row'], $this->o['L_old'], $this->o['TELE_old'], $this->o['TELE_row'], $this->o['OLD_old'], $ff, $retired];
        $this->assertSame($all, $ids('likha'));

        $this->artisan('company:tag-own')->assertExitCode(0);
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
        Company::flush();
        OrderPages::flush();

        $this->assertSame($all, $ids('likha'));
        $this->assertSame([$this->o['I_row']], $ids('incepxion'));
        $this->assertSame('likha', OrderPages::companyOf($ff, 'FF'));
        $this->assertSame('likha', OrderPages::companyOf($retired, 'Gone Page'));
    }

    public function test_368e_1_tag_own_writes_order_rows_with_the_page_id_and_logs_kind_orders(): void
    {
        Log::spy();
        $this->artisan('company:tag-own')->expectsOutputToContain('Tagged 3 order(s) as likha')->assertExitCode(0);

        $rows = DB::table(OrderPages::TABLE)->orderBy('macro_output_id')->get()->keyBy('macro_output_id');
        // The rows that were there are unchanged; the three old orders get the server's company (NULL), their page id
        // from page settings (active, else inactive), NULL for a channel name, and no created_at.
        $this->assertSame('1001', $rows[$this->o['L_row']]->page_id);
        $this->assertSame('incepxion', $rows[$this->o['I_row']]->host_scope);
        foreach (['L_old' => '1001', 'TELE_old' => null, 'OLD_old' => '1009'] as $k => $pageId) {
            $r = $rows[$this->o[$k]];
            $this->assertNull($r->host_scope, $k);
            $this->assertSame($pageId, $r->page_id, $k);
            $this->assertNull($r->created_at, $k);
        }
        $this->assertCount(6, $rows);
        Log::shouldHaveReceived('notice')->with(CompanyOwnTags::LOG, \Mockery::on(fn ($c) => $c['kind'] === 'orders' && $c['count'] === 3
            && $c['first'] === $this->o['L_old'] && $c['last'] === $this->o['OLD_old']))->once();

        // Rerun: nothing left.
        $this->artisan('company:tag-own')->expectsOutputToContain('nothing to tag')->assertExitCode(0);
        $this->assertSame(6, DB::table(OrderPages::TABLE)->count());
    }

    public function test_368e_1_the_dry_run_counts_and_writes_nothing(): void
    {
        $before = [DB::table(OrderPages::TABLE)->count(), DB::table('page_settings')->count(), DB::table('app_settings')->count()];
        $this->artisan('company:tag-own', ['--dry-run' => true])
            ->expectsOutputToContain('Would tag 3 order(s) as likha')
            ->expectsOutputToContain('Would tag 3 page(s) as likha: Shop L, Old Shop, TELE SALES 1')
            ->assertExitCode(0);
        $this->assertSame($before, [DB::table(OrderPages::TABLE)->count(), DB::table('page_settings')->count(), DB::table('app_settings')->count()]);
    }

    public function test_368e_1_activation_refuses_while_orders_have_no_row_and_shows_the_count(): void
    {
        // Pages and users tagged by hand, the orders not yet.
        foreach (['Shop L', 'Old Shop', 'TELE SALES 1'] as $p) {
            DB::table('page_settings')->insert(['page_name' => $p, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([$this->ceo, $this->staff] as $u) DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $u->id, 'value' => 'likha']);
        Company::flush();

        $this->artisan('company:activate', ['company' => 'incepxion'])
            ->expectsOutputToContain('0 page(s) and 0 user(s) of likha have no company row. 3 order(s) of likha have no company row')
            ->assertExitCode(1);
        $this->assertFalse(Company::isActive('incepxion'));
    }

    public function test_368e_1_batches_resume_from_an_id_and_skip_another_company_s_orders(): void
    {
        // More than one batch: ORDER_BATCH is 2000, so 2,100 old orders of Shop L make two inserts.
        $tpl = (array) DB::table('macro_output')->where('id', $this->o['L_old'])->first();
        unset($tpl['id']);
        foreach (array_chunk(array_fill(0, 2100, $tpl), 10) as $chunk) DB::table('macro_output')->insert($chunk);
        $i2 = $this->macro('Shop I'); // the moved-in company's order with no row: not the server's to tag
        $max = (int) DB::table('macro_output')->max('id');

        // Resume after an id: only the orders above it.
        $this->artisan('company:tag-own', ['--from-id' => $max - 10])->assertExitCode(0);
        $this->assertSame(9, DB::table(OrderPages::TABLE)->where('macro_output_id', '>', $max - 10)->count(), 'the ten ids above, less the moved-in one');
        $this->assertSame(9, DB::table(OrderPages::TABLE)->whereNull('created_at')->count());
        $this->assertFalse(DB::table(OrderPages::TABLE)->where('macro_output_id', $i2)->exists());

        Log::spy();
        $this->artisan('company:tag-own')->assertExitCode(0);
        Log::shouldHaveReceived('notice')->with(CompanyOwnTags::LOG, \Mockery::on(fn ($c) => $c['kind'] === 'orders' && $c['count'] === 2000))->once();
        $this->assertFalse(DB::table(OrderPages::TABLE)->where('macro_output_id', $i2)->exists());
        $this->assertSame(0, CompanyOwnTags::orderCount());
    }

    public function test_368e_1_one_company_the_order_reads_stay_today_s_sql_after_tag_own(): void
    {
        // A server with one company (no row names another): tag-own's rows change no read.
        DB::table('page_settings')->where('provider', Company::PROVIDER)->delete();
        DB::table('app_settings')->where('key', Company::USER_PREFIX . $this->iCeo->id)->delete();
        Company::flush();
        $this->assertTrue(Company::single());
        $sql = fn () => $this->sqlOf(fn () => Company::as('likha', fn () => OrderPages::scope(DB::table('macro_output'), 'PAGE')->pluck('id')->all()));
        $base = $sql();
        $this->artisan('company:tag-own')->assertExitCode(0);
        Company::flush();
        $this->assertTrue(Company::single());
        $this->assertSame($base, $sql());
        $this->assertStringNotContainsString(OrderPages::TABLE, implode("\n", $base));
    }
}
