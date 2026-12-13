<?php

namespace Tests\Feature\CompanyMove;

use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372, owner's rulings of 2026-12-13:
 *  - channel names (TELE, 4RO, FF, ...) that both companies use stay shared: --plan does not refuse them, the move writes
 *    no page company row for them, company:activate (368g G3) accepts them once every order has its company row, and
 *    each company sees only its own orders of that name (macro_output_pages.host_scope decides);
 *  - the page-level tables with no company column (daily_page_primary_item, page_day_*, supply_excluded_pages, ...) keep
 *    the target's rows for a shared channel name: the source's rows for it are left out and counted;
 *  - a name both use that is not a channel of both still refuses;
 *  - Q5: the rows skip_on leaves out (a waybill the target holds) are counted by --plan and --verify.
 * The source is Likha's database, the target Incepxion's (APP_COMPANY incepxion).
 */
class SharedChannelsTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private const DAY = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        CompanyOwnTags::$pauseMs = 0;
        // each company's channel list (368c-6); the template holds likha's on both sides (4ro,tele,tcp,rid,ff,manual)
        $this->setting($this->tgt(), 'company.incepxion.orders.channel_prefixes', '4ro,tele,tcp,rid');
        $this->user($this->src(), 1, 'one@likha.test');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
    }

    protected function tearDown(): void
    {
        CompanyOwnTags::$pauseMs = 200;
        parent::tearDown();
    }

    private function orders(\Illuminate\Database\Connection $db, array $pages): void
    {
        foreach ($pages as $id => $page) {
            $db->table('macro_output')->insert(['id' => $id, 'PAGE' => $page, 'created_at' => now()->subDays(100 - $id), 'updated_at' => now()->subDays(100 - $id)]);
        }
    }

    private function run_(string $command, array $args = []): array
    {
        $code = Artisan::call($command, $args);
        Company::flush();
        OrderPages::flush();

        return [$code, Artisan::output()];
    }

    private function all(): void
    {
        foreach (['setup', 'recent', 'history'] as $phase) {
            [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--target-is-copy' => true, '--phase' => $phase]);
            $this->assertSame(0, $code, $phase . ': ' . $out);
        }
    }

    /** @return array<int, int> the order ids of $page that company $co sees */
    private function seen(string $co, string $page): array
    {
        return OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)->where('PAGE', $page)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    public function test_a_channel_name_of_both_companies_moves_activates_and_each_company_sees_only_its_own_orders(): void
    {
        $this->orders($this->src(), [1 => 'Likha Shop', 2 => 'TELE Ana', 3 => 'TELE Ana']);
        // on Likha's server, tag-own gave the channel name its company row: not moved (the target's row stays)
        $this->page($this->src(), 'TELE Ana', Company::PROVIDER, Company::KEY, 'likha');
        $this->orders($this->tgt(), [1 => 'TELE Ana', 2 => 'Incep Shop']);
        // page-level rows on the shared name on both sides, and one only Likha has
        foreach ([$this->src(), $this->tgt()] as $i => $db) {
            $db->table('daily_page_primary_item')->insert(['ts_date' => self::DAY, 'page_key' => 'tele ana', 'page_label' => 'TELE Ana', 'primary_item' => $i ? 'Tea' : 'Soap', 'primary_item_key' => $i ? 'tea' : 'soap', 'primary_orders' => 1, 'total_orders_all' => 1]);
            $db->table('page_day_actions')->insert(['page_key' => 'tele ana', 'ts_date' => self::DAY, 'comment' => $i ? 'incep note' : 'likha note']);
        }
        $this->src()->table('daily_page_primary_item')->insert(['ts_date' => self::DAY, 'page_key' => 'likha shop', 'page_label' => 'Likha Shop', 'primary_item' => 'Soap', 'primary_item_key' => 'soap', 'primary_orders' => 1, 'total_orders_all' => 1]);
        $this->src()->table('supply_excluded_pages')->insert(['page_name' => 'TELE Ana']);

        // the rehearsal's step 3: the target's own pages, users and orders get their company rows first
        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);
        $this->assertSame('incepxion', Company::tagOf('TELE Ana'));

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('No blockers.', $out);
        $this->assertStringContainsString('shared channel names (both companies keep them; no page company row is written, each order keeps its company row): TELE Ana', $out);
        $this->assertStringContainsString('daily_page_primary_item: 1 row(s) left out on shared channel names', $out);
        $this->assertStringContainsString('page_day_actions: 1 row(s) left out on shared channel names', $out);
        $this->assertStringContainsString('supply_excluded_pages: 1 row(s) left out on shared channel names', $out);
        $this->assertStringContainsString('page_settings: 1 row(s) left out on shared channel names', $out);

        $this->all();

        // no page company row for the shared name: the target's own row stays the only one
        $this->assertSame(['incepxion'], DB::table('page_settings')->where('page_name', 'TELE Ana')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->pluck('value')->all());
        $this->assertSame('likha', DB::table('page_settings')->where('page_name', 'Likha Shop')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->value('value'));
        // the page-level tables keep the target's rows for the shared name (their meaning for incepxion is unchanged)
        $this->assertSame(['tea'], DB::table('daily_page_primary_item')->where('page_key', 'tele ana')->pluck('primary_item_key')->all());
        $this->assertSame(1, DB::table('daily_page_primary_item')->where('page_key', 'likha shop')->count());
        $this->assertSame(['incep note'], DB::table('page_day_actions')->where('page_key', 'tele ana')->pluck('comment')->all());
        $this->assertSame(0, DB::table('supply_excluded_pages')->count());
        // every moved order has its likha row
        $this->assertSame(['likha', 'likha', 'likha'], DB::table('macro_output_pages')->whereBetween('macro_output_id', [self::O + 1, self::O + 3])->orderBy('macro_output_id')->pluck('host_scope')->all());

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/daily_page_primary_item\s+OK\s+expected 1, found 1, .*left out: shared channel names 1/', $out);
        $this->assertMatchesRegularExpression('/page_day_actions\s+OK\s+expected 0, found 0, .*left out: shared channel names 1/', $out);

        // the rehearsal's step 6 and 7: tag-own again, then activate
        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);
        $this->freezeAndCatchUp();
        [$code, $out] = $this->run_('company:activate', ['company' => 'likha']);
        $this->assertSame(0, $code, $out);
        $this->assertTrue(Company::isActive('likha'));
        $this->assertStringContainsString("Shared channel names (each order's company row decides who sees it): TELE Ana.", $out);

        $this->assertSame([self::O + 2, self::O + 3], $this->seen('likha', 'TELE Ana'));
        $this->assertSame([1], $this->seen('incepxion', 'TELE Ana'));
    }

    public function test_a_name_both_use_that_is_not_a_channel_of_both_still_refuses(): void
    {
        // Shop X: no channel; FF 1: a channel of likha only (incepxion's list has no ff); TELE 2: a channel of both
        $this->orders($this->src(), [1 => 'Shop X', 2 => 'FF 1', 3 => 'TELE 2']);
        $this->orders($this->tgt(), [1 => 'Shop X', 2 => 'FF 1', 3 => 'TELE 2']);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString("- page Shop X already has rows of the target's own company; likha has no Facebook page id for it, incepxion has no Facebook page id for it\n", str_replace("\r", '', $out));
        $this->assertStringContainsString("- page FF 1 already has rows of the target's own company (a channel of likha but not in incepxion's channel list)", $out);
        $this->assertStringNotContainsString('page TELE 2', $out);
        $this->assertStringContainsString('shared channel names (both companies keep them; no page company row is written, each order keeps its company row): TELE 2', $out);

        // after tag-own the names belong to incepxion on the target: the same refusal, worded for it
        $this->run_('company:tag-own');
        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('- page Shop X belongs to incepxion on the target', $out);
        $this->assertStringNotContainsString('page TELE 2', $out);
    }

    /** Q5: the waybills the target already holds stay the target's; --plan and --verify count them. */
    public function test_plan_and_verify_count_the_rows_skip_on_leaves_out(): void
    {
        $this->src()->table('from_jnts')->insert([['id' => 1, 'waybill_number' => 'W1', 'created_at' => now()], ['id' => 2, 'waybill_number' => 'W2', 'created_at' => now()]]);
        $this->tgt()->table('from_jnts')->insert(['id' => 1, 'waybill_number' => 'W1', 'created_at' => now()]);
        $this->src()->table('jnt_return_scanned')->insert(['id' => 1, 'waybill_number' => 'R1']);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("from_jnts: 1 row(s) left out, the target already holds their waybill_number (the target's row stays, as incepxion's)", $out);
        $this->assertStringContainsString("jnt_return_scanned: 0 row(s) left out, the target already holds their waybill_number", $out);

        $this->all();

        $this->assertSame(['W1' => null, 'W2' => 'likha'], DB::table('from_jnts')->orderBy('waybill_number')->pluck('host_scope', 'waybill_number')->all());
        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/from_jnts\s+OK\s+expected 1, found 1, .*left out: held by the target 1/', $out);
        $this->assertMatchesRegularExpression('/jnt_return_scanned\s+OK\s+expected 1, found 1, .*left out: held by the target 0/', $out);
    }
}
