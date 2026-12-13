<?php

namespace Tests\Feature\Company\S368c;

use App\Models\AppSetting;
use App\Models\BotcakeChat;
use App\Models\ChatblastBroadcast;
use App\Models\Cogs;
use App\Models\User;
use App\Services\Broadcast;
use App\Services\Chatbot\TicketPool;
use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\ActiveCompanies;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 368c "Done when": one server (one database built from every migration) with two active companies. likha is the
 * server's own company (Shop L), incepxion the second (Shop I). It shows:
 * - each company's staff see only their rows on each screen family (chatbot, orders, ads, J&T, items);
 * - the bot pool runs each ticket with its page's company keys;
 * - the schedule loop runs each per-company command once per active company;
 * - an inactive company gets no schedule run and no login.
 * The deeper tests of each item are in the family folders (368b/A–E, 368c/S2–S4) and BackgroundPerCompanyTest.
 */
class DoneWhenTest extends JntCompanyTestCase
{
    /** Per-company commands of the D7 loop (routes/console.php, "PER-COMPANY COMMANDS"). */
    private const PER_COMPANY = ['order-encode:compare', 'order-encode:compare-final', 'order-encode:forbeast-resume',
        'order-encode:notes-build --days=3', 'jnt:track-sync-auto', 'telesms:orders-resume'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->assertSame(['likha', 'incepxion'], Company::active());
    }

    private function user(string $co, string $role = 'CEO'): User
    {
        return $this->signIn($co, $role);
    }

    // ---- 1. Each company's staff see only their rows on each screen family ----

    public function test_chatbot_family_page_pickers_and_broadcasts_are_per_company(): void
    {
        foreach (['Shop L' => 1001, 'Shop I' => 2001] as $page => $id) app(\App\Services\PageSettings::class)->set($page, 'botcake', 'page_id', $id);
        BotcakeChat::forgetPageMap();
        $mk = fn (string $co, string $page, string $id) => Company::as($co, fn () => ChatblastBroadcast::create(['kind' => 'broadcast-' . $co,
            'name' => 'Sale ' . $co, 'pages' => [$page], 'days' => [['Sale']], 'broadcast' => ['state' => Broadcast::DRAFT, 'cap' => 300, 'queued_all' => true,
                'filters' => [], 'flow' => null, 'pages' => [$page => ['page_id' => $id, 'count' => 1, 'flow_id' => '1', 'flow_name' => 'F', 'error' => null, 'paused' => null, 'hash' => null]]]]));
        $l = $mk('likha', 'Shop L', '1001');
        $i = $mk('incepxion', 'Shop I', '2001');

        foreach (['likha' => [['Shop L' => 1001], $l->id], 'incepxion' => [['Shop I' => 2001], $i->id]] as $co => [$pages, $broadcast]) {
            $this->user($co);
            $this->assertSame($pages, (array) $this->get('/chatbot/health')->assertOk()->viewData('pages'), $co);
            $this->assertSame([$broadcast], array_column($this->getJson('/chatblast/broadcast/data')->assertOk()->json('broadcasts'), 'id'), $co);
        }
    }

    public function test_orders_family_the_macro_sheet_list_is_per_company(): void
    {
        $l = $this->order('Shop L');
        $i = $this->order('Shop I');

        foreach (['likha' => $l, 'incepxion' => $i] as $co => $id) {
            $this->user($co);
            $res = $this->get('/macro/gsheet/index')->assertOk();
            $this->assertSame([$id], collect($res->viewData('records')->items())->pluck('id')->all(), $co);
        }
    }

    public function test_ads_family_the_campaign_list_is_per_company(): void
    {
        foreach (['L' => 'likha', 'I' => 'incepxion'] as $s => $co) {
            DB::table('ads_manager_reports')->insert(['day' => '2026-12-05', 'page_name' => "Shop {$s}", 'campaign_id' => "c{$s}", 'campaign_name' => "Camp {$s}",
                'ad_set_id' => "s{$s}", 'ad_set_name' => "Set {$s}", 'ad_set_delivery' => 'active', 'campaign_delivery' => 'active', 'ad_id' => "a{$s}",
                'amount_spent_php' => 100, 'impressions' => 1000, 'reach' => 900, 'purchases' => 2, 'host_scope' => Company::hostValue($co)]);
        }
        // Each company's staff and CEO, the owner (a CEO of likha) included, see their own company's (spec 368k).
        foreach ([['likha', 'Marketing', ['Camp L']], ['incepxion', 'CEO', ['Camp I']], ['likha', 'CEO', ['Camp L']]] as [$co, $role, $camps]) {
            $this->user($co, $role);
            $rows = $this->getJson('/ads_manager/campaigns/data?level=campaigns&start_date=2026-12-01&end_date=2026-12-10')->assertOk()->json('rows');
            $names = array_column($rows, 'campaign_name');
            sort($names);
            $this->assertSame($camps, $names, "$co $role");
        }
    }

    public function test_jnt_family_the_dashboard_and_the_export_are_per_company_by_host_scope(): void
    {
        $this->mysqlFunctions();
        $this->jnt('Sender L', ['waybill_number' => 'WBL1']);
        $this->jnt('Sender I', ['waybill_number' => 'WBI1']);
        $this->jnt('Sender I', ['waybill_number' => 'WBI2']);
        $this->jnt('Sender L', ['waybill_number' => 'WBX1', 'host_scope' => 'incepxion']); // uploaded by incepxion under likha's shop name

        foreach (['likha' => [['Sender L'], 1], 'incepxion' => [['Sender I', 'Sender L'], 3]] as $co => [$senders, $count]) {
            $this->user($co);
            $items = $this->get('/jnt/dashboard')->assertOk()->viewData('data')->items();
            $this->assertSame($senders, collect($items)->pluck('sender')->unique()->sort()->values()->all(), $co);
            // Amendment 368c-1 at the merge: the export reads from_jnts by host_scope, not by the sender mapping.
            $this->assertSame($count, $this->postJson('/macro/export/count', ['table' => 'from_jnts'])->assertOk()->json('count'), $co);
        }
    }

    public function test_items_family_the_cogs_grid_is_per_company(): void
    {
        DB::table('macro_output')->insert(['ITEM_NAME' => 'SOAP', 'PAGE' => 'Shop L', 'TIMESTAMP' => '2026-12-03 10:15:00', 'STATUS' => 'PROCEED', 'ts_date' => '2026-12-03']);
        DB::table('macro_output')->insert(['ITEM_NAME' => 'CREAM', 'PAGE' => 'Shop I', 'TIMESTAMP' => '2026-12-03 10:15:00', 'STATUS' => 'PROCEED', 'ts_date' => '2026-12-03']);
        Cogs::create(['item_name' => 'SOAP', 'date' => '2026-12-01', 'unit_cost' => 50]);
        Company::as('incepxion', fn () => Cogs::create(['item_name' => 'CREAM', 'date' => '2026-12-01', 'unit_cost' => 30]));

        foreach (['likha' => 'SOAP', 'incepxion' => 'CREAM'] as $co => $item) {
            $this->user($co);
            $rows = $this->getJson('/item/cogs/grid?month=2026-12')->assertOk()->json('rows');
            $this->assertSame([$item], array_column($rows, 'item_name'), $co);
        }
    }

    // ---- 2. The bot pool sends with each page's company keys ----

    public function test_the_bot_pool_runs_each_ticket_with_its_page_company_keys(): void
    {
        config(['services.gateway.key' => 'gw_likha_not_real', 'services.openai.key' => 'sk-likha-not-real']);
        foreach (['services.gateway.key' => 'gw_incepxion_not_real', 'services.openai.key' => 'sk-incepxion-not-real'] as $key => $value) {
            DB::table('app_settings')->updateOrInsert(['key' => CompanyConfig::rowKey($key, 'incepxion')],
                ['value' => CompanyConfig::secret($key) ? Crypt::encryptString($value) : $value]);
        }
        Company::flush();
        $pool = new class extends TicketPool {
            public function tick(bool $claim = true): int { return 0; }
            protected function recover(): void {}
            protected function sweep(): void {}
            /** @return array{0: ?string, 1: mixed} the ticket's company and the keys its work sees */
            public function runTicket(string $id, string $page): array
            {
                $co = $this->takeCompany($id, $page);

                return [$co, $this->asTicket($id, fn () => [Company::current(), config('services.gateway.key'), config('services.openai.key')])];
            }
        };

        $this->assertSame(['likha', ['likha', 'gw_likha_not_real', 'sk-likha-not-real']], $pool->runTicket('t1', 'Shop L'));
        $this->assertSame(['incepxion', ['incepxion', 'gw_incepxion_not_real', 'sk-incepxion-not-real']], $pool->runTicket('t2', 'Shop I'));
        $this->assertSame([null, ['likha', 'gw_likha_not_real', 'sk-likha-not-real']], $pool->runTicket('t3', 'Shop Nobody'), 'D9: no company, never taken');
        $this->assertSame(['likha', 'gw_likha_not_real'], [Company::current(), config('services.gateway.key')], 'the pool process stays in its own company');
    }

    // ---- 3. The schedule loop runs each per-company command once per active company ----

    /** @return array<string, int> "command line" => how many entries */
    private function schedule(): array
    {
        \Illuminate\Support\Facades\Schedule::swap($schedule = new Schedule());
        require base_path('routes/console.php');
        $out = [];
        foreach ($schedule->events() as $e) {
            $line = preg_replace('/^.*artisan["\']? /', '', (string) $e->command);
            $out[$line] = ($out[$line] ?? 0) + 1;
        }

        return $out;
    }

    public function test_the_schedule_loop_runs_each_per_company_command_once_per_active_company(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'company.acme.name'], ['value' => 'Acme']);
        Company::flush();
        ActiveCompanies::activate('acme');
        $this->assertSame(['likha', 'incepxion', 'acme'], Company::active());

        $s = $this->schedule();
        foreach (self::PER_COMPANY as $cmd) {
            $this->assertSame(1, $s[$cmd] ?? 0, 'the server company: ' . $cmd);
            foreach (['incepxion', 'acme'] as $co) $this->assertSame(1, $s[$cmd . ' --company=' . $co] ?? 0, $co . ': ' . $cmd);
            $this->assertArrayNotHasKey($cmd . ' --company=likha', $s);
        }
    }

    // ---- 4. An inactive company gets no schedule run and no login ----

    public function test_an_inactive_company_gets_no_schedule_run_and_no_login(): void
    {
        $user = User::create(['name' => 'Ina', 'email' => 'ina@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'CEO']);
        AppSetting::set(Company::USER_PREFIX . $user->id, 'incepxion');
        $this->artisan('company:deactivate', ['company' => 'incepxion'])->assertSuccessful();
        Company::flush();
        $this->assertSame(['likha'], Company::active());

        $this->assertSame([], array_values(array_filter(array_keys($this->schedule()), fn ($c) => str_contains($c, '--company'))));
        foreach (self::PER_COMPANY as $cmd) {
            $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call(strtok($cmd, ' '), ['--company' => 'incepxion']), $cmd . ' refuses the inactive company');
        }

        $this->from('/login')->post('/login', ['email' => 'ina@example.test', 'password' => 'secret-password'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => Company::INACTIVE_SIGN_IN]);
        $this->assertGuest();
    }

    /** One order of $page on 2026-12-10 (or $over['ts_date']). */
    private function order(string $page, array $over = []): int
    {
        $day = $over['ts_date'] ?? '2026-12-10';

        return (int) DB::table('macro_output')->insertGetId($over + ['PAGE' => $page, 'TIMESTAMP' => '10:15 ' . \Carbon\Carbon::parse($day)->format('d-m-Y'),
            'ts_date' => $day, 'FULL NAME' => 'Ana ' . $page, 'PHONE NUMBER' => '9171234567', 'ADDRESS' => 'Blk 5', 'PROVINCE' => 'CEBU', 'CITY' => 'CEBU CITY',
            'BARANGAY' => 'LAHUG', 'ITEM_NAME' => '1 x SOAP', 'COD' => '500', 'created_at' => now(), 'updated_at' => now()]);
    }
}
