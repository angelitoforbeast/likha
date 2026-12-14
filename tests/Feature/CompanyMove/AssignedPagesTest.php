<?php

namespace Tests\Feature\CompanyMove;

use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use App\Support\CompanyMove\AssignedPages;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372, owner's rulings after the first rehearsal (2026-12-13):
 *  - page names assigned to the moving company (database/company_move/pages.php): the name becomes likha's, the target's
 *    older orders under it stay incepxion's through their macro_output_pages row, likha's orders move as usual;
 *  - "Unknown ad" (the ad spend with no page) stays the target's: likha's rows under it are left out;
 *  - the rows of the botcake:stress-page test page ids (990000000000001 to ...099) are never moved and are counted.
 */
class AssignedPagesTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private string $pagesFile;

    protected function setUp(): void
    {
        parent::setUp();
        CompanyOwnTags::$pauseMs = 0;
        $this->pagesFile = dirname($this->sourceFile) . DIRECTORY_SEPARATOR . 'pages.php';
        file_put_contents($this->pagesFile, "<?php\nreturn ['likha' => ['Samantha Cruz']];\n");
        config(['company_move.pages_file' => $this->pagesFile]);
        AssignedPages::flush();
        $this->setting($this->tgt(), 'company.incepxion.orders.channel_prefixes', '4ro,tele,tcp,rid');
        $this->user($this->src(), 1, 'one@likha.test');
        $this->page($this->src(), 'Samantha Cruz', 'botcake', 'page_id', '555');
    }

    protected function tearDown(): void
    {
        @unlink($this->pagesFile);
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

        return [$code, str_replace("\r", '', Artisan::output())];
    }

    private function all(): void
    {
        foreach (['setup', 'recent', 'history'] as $phase) {
            [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--target-is-copy' => true, '--phase' => $phase]);
            $this->assertSame(0, $code, $phase . ': ' . $out);
        }
    }

    /** @return array<int, int> */
    private function seen(string $co, string $page): array
    {
        return OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)->where('PAGE', $page)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** The rehearsal's state: incepxion holds older copies, and an earlier tag-own stamped the name incepxion. */
    private function rehearsalState(): void
    {
        $this->orders($this->src(), [1 => 'Samantha Cruz', 2 => 'Samantha Cruz', 3 => 'Likha Shop']);
        $this->orders($this->tgt(), [1 => 'Samantha Cruz', 2 => 'Samantha Cruz', 3 => 'samantha cruz ', 4 => 'Incep Shop']);
        $this->page($this->tgt(), 'Samantha Cruz', Company::PROVIDER, Company::KEY, 'incepxion');
        // one older copy already has its row (an earlier tag-own: NULL = the server's company); two have none
        DB::table('macro_output_pages')->insert(['macro_output_id' => 1, 'page_id' => null, 'host_scope' => null, 'created_at' => null]);
        Company::flush();
    }

    public function test_the_plan_lists_an_assigned_name_with_the_target_orders_that_stay_and_does_not_refuse_it(): void
    {
        $this->rehearsalState();

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);

        $this->assertStringNotContainsString('- page Samantha Cruz', $out);
        $this->assertStringContainsString("note: page Samantha Cruz: assigned to likha (database/company_move/pages.php); the target's 3 order(s) under it stay incepxion's (2 get their company row in setup); setup sets its company row from incepxion to likha", $out);
        $this->assertSame(['incepxion'], DB::table('page_settings')->where('page_name', 'Samantha Cruz')->where('provider', Company::PROVIDER)->pluck('value')->all(), 'the plan writes nothing');
        $this->assertSame(1, DB::table('macro_output_pages')->count());
    }

    /** 372w: after activation the company's new orders are made here (own ids) with its company row, under its names. */
    private function newOrderAfterActivation(bool $active): void
    {
        $this->rehearsalState();
        DB::table('macro_output')->insert(['id' => 10, 'PAGE' => 'Samantha Cruz', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('macro_output_pages')->insert(['macro_output_id' => 10, 'page_id' => null, 'host_scope' => 'likha', 'created_at' => null]);
        if ($active) $this->setting($this->tgt(), Company::activeKey('likha'), '1');
        Company::flush();
        $this->assertSame($active, Company::isActive('likha'));
    }

    public function test_372w_after_activation_the_plan_notes_an_assigned_name_with_the_companys_new_order_and_gives_the_token(): void
    {
        $this->newOrderAfterActivation(true);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("note: after activation, not a blocker: page Samantha Cruz is assigned to likha but 1 of the target's own orders under it have another company's row", $out);
        $this->assertStringNotContainsString('Refused', $out);
        $this->assertMatchesRegularExpression('/No blockers\. Token for --confirm-live today: \S+/', $out);
    }

    public function test_372w_before_activation_the_same_data_still_refuses(): void
    {
        $this->newOrderAfterActivation(false);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString("- page Samantha Cruz is assigned to likha but 1 of the target's own orders under it have another company's row", $out);
        $this->assertStringNotContainsString('after activation, not a blocker', $out);
        $this->assertStringNotContainsString('Token for --confirm-live', $out);
    }

    public function test_372w_after_activation_a_unique_refusal_still_blocks(): void
    {
        $this->newOrderAfterActivation(true);
        $this->tgt()->statement('DROP INDEX chatblast_campaigns_kind_company_unique');
        $this->tgt()->statement('CREATE UNIQUE INDEX chatblast_campaigns_kind_unique ON chatblast_campaigns (kind)');

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('- chatblast_campaigns has a unique key on (kind) without the company (migrate the target: 368210)', $out);
        $this->assertStringContainsString('note: after activation, not a blocker: page Samantha Cruz', $out);
        $this->assertStringNotContainsString('Token for --confirm-live', $out);
    }

    public function test_setup_pins_the_target_orders_retags_the_name_and_each_company_sees_its_own_orders(): void
    {
        $this->rehearsalState();
        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);

        $this->all();

        $this->assertSame(['likha'], DB::table('page_settings')->where('page_name', 'Samantha Cruz')->where('provider', Company::PROVIDER)->where('key', Company::KEY)->pluck('value')->all());
        $this->assertSame('likha', Company::tagOf('Samantha Cruz'));
        // the target's older copies: not deleted, each with a row naming incepxion
        $this->assertSame(['incepxion', 'incepxion', 'incepxion'], DB::table('macro_output_pages')->whereIn('macro_output_id', [1, 2, 3])->orderBy('macro_output_id')->pluck('host_scope')->all());
        $this->assertSame(4, DB::table('macro_output')->where('id', '<', self::O)->count());
        $this->assertSame(['likha', 'likha'], DB::table('macro_output_pages')->whereIn('macro_output_id', [self::O + 1, self::O + 2])->pluck('host_scope')->all());

        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);
        $this->freezeAndCatchUp();
        [$code, $out] = $this->run_('company:activate', ['company' => 'likha']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Pages assigned to likha by the move', $out);

        $this->assertSame([1, 2], $this->seen('incepxion', 'Samantha Cruz'), 'incepxion sees what it saw before');
        $this->assertSame([self::O + 1, self::O + 2], $this->seen('likha', 'Samantha Cruz'));

        // a second setup after activation is refused (372l M1) and changes nothing
        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--target-is-copy' => true, '--phase' => 'setup']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('Refused: likha is active on this server; --phase=setup would put its settings and rows back', $out);
        $this->assertSame(['likha'], DB::table('page_settings')->where('page_name', 'Samantha Cruz')->where('provider', Company::PROVIDER)->pluck('value')->all());
    }

    public function test_an_order_the_target_makes_under_an_assigned_name_after_setup_without_its_company_row_blocks_activation(): void
    {
        $this->rehearsalState();
        $this->all();
        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);
        // after setup, an incepxion order under the name with no company row: catchup pins it as incepxion's
        DB::table('macro_output')->insert(['id' => 8, 'PAGE' => 'Samantha Cruz', 'created_at' => now(), 'updated_at' => now()]);
        $this->freezeAndCatchUp();
        $this->assertSame('incepxion', DB::table('macro_output_pages')->where('macro_output_id', 8)->value('host_scope'));
        // one made after the catchup has no row: activation refuses rather than make it likha's
        DB::table('macro_output')->insert(['id' => 9, 'PAGE' => 'Samantha Cruz', 'created_at' => now(), 'updated_at' => now()]);

        [$code, $out] = $this->run_('company:activate', ['company' => 'likha']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('1 order(s) of incepxion have no company row', $out);
        $this->assertFalse(Company::isActive('likha'));
        // the second check (CompanyOwnTags::sharedOrderPages) names the assigned name, should the first one ever pass
        $this->assertSame(1, CompanyOwnTags::sharedOrderPages('likha')['samantha cruz']['bare'] ?? null);

        // tag-own gives it incepxion's row (the name is likha's, the order stays incepxion's); activation goes through
        [$code, $out] = $this->run_('company:tag-own');
        $this->assertSame(0, $code, $out);
        $this->assertSame('incepxion', DB::table('macro_output_pages')->where('macro_output_id', 9)->value('host_scope'));
        [$code, $out] = $this->run_('company:activate', ['company' => 'likha']);
        $this->assertSame(0, $code, $out);
        $this->assertSame([1, 2, 8, 9], $this->seen('incepxion', 'Samantha Cruz'));
    }

    public function test_pin_adds_rows_only_for_orders_without_one(): void
    {
        $this->rehearsalState();
        DB::table('macro_output_pages')->where('macro_output_id', 1)->update(['host_scope' => 'incepxion']);
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            if (str_contains($q->sql, 'macro_output_pages') && str_starts_with(strtolower($q->sql), 'insert')) $sql[] = $q->sql;
        });
        $this->assertSame(2, AssignedPages::pin(new \App\Support\CompanyMove\Context('likha'), 'Samantha Cruz'));
        foreach ($sql as $s) $this->assertStringNotContainsString('or ignore', strtolower($s));
        $this->assertSame([1 => 'incepxion', 2 => 'incepxion', 3 => 'incepxion'], DB::table('macro_output_pages')->orderBy('macro_output_id')->pluck('host_scope', 'macro_output_id')->all());
        $this->assertSame(0, AssignedPages::pin(new \App\Support\CompanyMove\Context('likha'), 'Samantha Cruz'));
    }

    public function test_tag_own_does_not_stamp_an_assigned_name_for_the_target_and_names_the_target_on_its_orders(): void
    {
        $this->orders($this->tgt(), [1 => 'Samantha Cruz', 2 => 'Incep Shop']);

        [$code, $out] = $this->run_('company:tag-own');

        $this->assertSame(0, $code, $out);
        $this->assertNull(Company::tagOf('Samantha Cruz'));
        $this->assertSame('incepxion', Company::tagOf('Incep Shop'));
        $this->assertSame([1 => 'incepxion', 2 => null], DB::table('macro_output_pages')->orderBy('macro_output_id')->pluck('host_scope', 'macro_output_id')->all());
    }

    public function test_an_assigned_name_the_target_uses_for_more_than_orders_refuses(): void
    {
        $this->rehearsalState();
        $this->page($this->tgt(), 'Samantha Cruz', 'botcake', 'page_id', '777');
        $this->tgt()->table('cpp_snapshots')->insert(['snapshot_date' => '2026-12-01', 'snapshot_bucket' => 'H10', 'snapshot_at' => now(), 'page_name' => 'Samantha Cruz', 'page_key' => 'samantha cruz']);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('- page Samantha Cruz is assigned to likha but the target uses it in cpp_snapshots.page_name, page_settings (settings other than its company row) too (decide those rows first)', $out);
    }

    public function test_unknown_ad_stays_the_targets_and_likhas_rows_under_it_are_left_out(): void
    {
        $row = fn (string $bucket, string $spent) => ['snapshot_date' => '2026-12-01', 'snapshot_bucket' => $bucket, 'snapshot_at' => now(), 'page_name' => 'Unknown ad', 'page_key' => 'unknown ad', 'amount_spent' => $spent];
        $this->src()->table('cpp_snapshots')->insert([$row('H10', '5.00'), $row('H11', '6.00')]);
        $this->tgt()->table('cpp_snapshots')->insert($row('H10', '9.00'));

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertStringNotContainsString('- page Unknown ad', $out);
        $this->assertStringContainsString("note: page Unknown ad: the ad spend with no page, written only by the server's own company (368b): likha's rows under it are left out", $out);
        $this->assertStringContainsString('cpp_snapshots: 2 row(s) left out on shared channel names', $out);

        $this->all();
        $this->assertSame(['9.00'], array_map(fn ($v) => number_format((float) $v, 2), DB::table('cpp_snapshots')->where('page_name', 'Unknown ad')->pluck('amount_spent')->all()));
        $this->assertSame(0, DB::table('page_settings')->where('page_name', 'Unknown ad')->where('provider', Company::PROVIDER)->count());
    }

    public function test_stress_test_page_ids_are_left_out_and_counted_and_others_still_refuse(): void
    {
        $row = fn (int $id, int $page) => ['id' => $id, 'page_id' => $page, 'psid' => 1, 'status' => 'sent', 'sent_at' => now()];
        $this->src()->table('chatbot_replies')->insert([$row(1, 990000000000001), $row(2, 990000000000020), $row(3, 990000000000099), $row(4, 555), $row(5, 990000000000100)]);

        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--plan' => true]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('note: chatbot_replies.page_id: 3 row(s) left out (stress test, page ids 990000000000001 to 990000000000099)', $out);
        $this->assertStringNotContainsString('- page id 99000000000000', $out);
        $this->assertStringContainsString('- page id 990000000000100 is used in chatbot_replies.page_id', $out, 'outside the range: still refused');

        // the copy leaves them out too (the refusal above set aside)
        $this->src()->table('chatbot_replies')->where('id', 5)->delete();
        $this->all();
        $this->assertSame([self::O + 4], DB::table('chatbot_replies')->pluck('id')->map(fn ($v) => (int) $v)->all());
        [$code, $out] = $this->run_('company:move', ['--from' => 'likha', '--verify' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/chatbot_replies\s+OK\s+expected 1, found 1, .*stress test 3/', $out);
    }
}
