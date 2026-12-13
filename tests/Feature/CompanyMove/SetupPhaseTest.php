<?php

namespace Tests\Feature\CompanyMove;

use App\Services\Chatbot\ChatbotPage;
use App\Support\Company;

/** Spec 372 S-372.A (plan) and the setup phase: the company works here from minute one, but stays inactive. */
class SetupPhaseTest extends MoveTestCase
{
    private function likhaData(): void
    {
        $this->user($this->src(), 1, 'owner@likha.test');
        $this->user($this->src(), 2, 'staff@likha.test', ['password_plain' => $this->sourceEncrypt('secret-2')]);
        $this->user($this->tgt(), 1, 'owner@incepxion.test');
        $this->src()->table('chatbot_flows')->insert(['id' => 2, 'name' => 'Main', 'graph' => '{"nodes":[]}']);
        $this->tgt()->table('chatbot_flows')->insert(['id' => 2, 'name' => 'Main', 'graph' => '{"nodes":[1]}']);
        $this->page($this->src(), 'Likha Shop', 'chatbot', 'flow_id', '2');
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
        $this->page($this->tgt(), 'Incep Shop', 'chatbot', 'flow_id', '2');
        $this->src()->table('macro_output')->insert(['id' => 7, 'PAGE' => 'Likha Shop', 'created_at' => now()->subDays(200)]);
    }

    public function test_S_372_A_the_plan_lists_every_table_with_its_phase_and_new_auto_increment_and_writes_nothing(): void
    {
        $this->likhaData();
        $before = $this->tgt()->table('app_settings')->count();
        $out = $this->moveOutput(['--plan' => true]);

        $this->assertStringContainsString('No blockers. Token for --confirm-live today:', $out);
        $this->assertMatchesRegularExpression('/\|\s*users\s*\|\s*setup\s*\|\s*special\s*\|\s*2\s*\|.*\|\s*1\s*\|\s*1000000103\s*\|\s*ok/', $out);
        $this->assertMatchesRegularExpression('/\|\s*macro_output\s*\|\s*recent\s*\|/', $out);
        $this->assertMatchesRegularExpression('/\|\s*chatbot_replies\s*\|\s*history\s*\|/', $out);
        $this->assertSame($before, $this->tgt()->table('app_settings')->count());
        $this->assertSame(0, $this->tgt()->table('users')->where('id', '>', self::OFFSET)->count());
    }

    /** The plan's notes for the owner: allowed IPs are never moved, and per-company keys the source never saved. */
    public function test_the_plan_lists_the_allowed_ips_and_the_per_company_keys_the_source_never_saved(): void
    {
        $this->likhaData();
        $this->src()->table('allowed_ips')->insert([['id' => 1, 'ip_address' => '203.0.113.7'], ['id' => 2, 'ip_address' => '203.0.113.8']]);
        $this->tgt()->table('allowed_ips')->insert(['id' => 1, 'ip_address' => '203.0.113.8', 'host_scope' => 'likha']);
        $this->setting($this->tgt(), 'chatblast.paused', '1');

        $out = $this->moveOutput(['--plan' => true]);

        $this->assertStringContainsString('note: allowed_ips: not moved (owner adds them by hand as likha): 1 IP(s): 203.0.113.7', $out);
        $this->assertStringContainsString('note: app_settings chatblast.paused is not on the source: likha reads its code default, not the target\'s value', $out);
        $this->assertStringContainsString('No blockers.', $out);
        $this->assertSame(0, $this->tgt()->table('allowed_ips')->where('ip_address', '203.0.113.7')->count());
    }

    public function test_S_372_A_the_plan_refuses_an_offset_collision_a_shared_email_and_an_old_unique_key(): void
    {
        $this->likhaData();
        $this->user($this->tgt(), self::OFFSET + 5, 'x@incepxion.test');
        $this->user($this->tgt(), 9, 'owner@likha.test');
        $this->tgt()->statement('DROP INDEX chatblast_campaigns_kind_company_unique');
        $this->tgt()->statement('CREATE UNIQUE INDEX chatblast_campaigns_kind_unique ON chatblast_campaigns (kind)');

        $out = $this->moveOutput(['--plan' => true]);

        $this->assertStringContainsString('users: the target already has 1 ids in 1000000001..1000000102 (offset collision)', $out);
        $this->assertStringContainsString('users: owner@likha.test is on both servers', $out);
        $this->assertStringContainsString('chatblast_campaigns has a unique key on (kind) without the company (migrate the target: 368210)', $out);
        $this->assertStringNotContainsString('Token for --confirm-live', $out);
        $this->assertSame(1, $this->move(['--phase' => 'setup']));
        $this->assertSame(0, $this->tgt()->table('chatbot_flows')->where('id', '>', self::OFFSET)->count());
    }

    public function test_the_overflow_check_knows_int_and_bigint_columns(): void
    {
        $limit = \App\Support\CompanyMove\Reservation::limit(...);
        $this->assertSame(2147483647, $limit(['type_name' => 'int', 'type' => 'int']));
        $this->assertSame(4294967295, $limit(['type_name' => 'int', 'type' => 'int unsigned']));
        $this->assertSame(PHP_INT_MAX, $limit(['type_name' => 'bigint', 'type' => 'bigint unsigned']));
        $this->assertNull($limit(['type_name' => 'varchar', 'type' => 'varchar(20)']));
        $this->assertLessThan(self::OFFSET * 3, $limit(['type_name' => 'int', 'type' => 'int'])); // offset 3e9 would refuse on int ids
    }

    public function test_setup_copies_users_pages_flows_and_settings_and_leaves_the_company_inactive(): void
    {
        $this->likhaData();
        $this->setting($this->src(), 'item_stock_start', '2026-01-01');

        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        Company::flush();

        $moved = $this->tgt()->table('users')->find(self::OFFSET + 2);
        $this->assertSame('staff@likha.test', $moved->email);
        $this->assertSame('secret-2', decrypt($moved->password_plain, false)); // encrypted again with this server's key
        $this->assertSame('likha', $this->targetValue('company.user.' . (self::OFFSET + 2)));
        $this->assertSame('Main (Likha)', $this->tgt()->table('chatbot_flows')->where('id', self::OFFSET + 2)->value('name'));
        $this->assertSame((string) (self::OFFSET + 2), $this->tgt()->table('page_settings')->where('page_name', 'Likha Shop')->where('key', 'flow_id')->value('value'));
        $this->assertSame('likha', Company::ofPage('Likha Shop'));
        $this->assertSame('2026-01-01', $this->targetValue('company.likha.item_stock_start'));
        $this->assertSame('0', $this->targetValue('company.likha.active'));
        $this->assertSame(0, $this->tgt()->table('macro_output')->count()); // orders are not setup

        // the server's own pages work as before (what an inactive company may do is spec 368c's)
        $this->assertNotNull(app(ChatbotPage::class)->flow('Incep Shop'));

        // the reserved range: the target's next users id is above it
        $this->assertSame(self::OFFSET + 2 + 100, (int) $this->tgt()->table('sqlite_sequence')->where('name', 'users')->value('seq'));
    }

    public function test_setup_writes_the_active_row_only_when_it_is_missing_and_never_1(): void
    {
        $this->likhaData();
        $this->setting($this->src(), 'company.likha.active', '1'); // the source's own row is not copied
        $this->setting($this->tgt(), 'company.likha.active', '1'); // turned on here by hand: setup is refused (372l M1), the row stays

        $this->assertSame(1, $this->move(['--phase' => 'setup']));
        $this->assertSame(1, $this->move(['--phase' => 'recent']));
        $this->assertSame('1', $this->targetValue('company.likha.active'));
        \App\Support\Company::flush();

        $this->tgt()->table('app_settings')->where('key', 'company.likha.active')->delete();
        foreach (['setup', 'recent', 'history'] as $phase) $this->assertSame(0, $this->move(['--phase' => $phase]));
        $this->assertSame('0', $this->targetValue('company.likha.active'));
        $this->assertSame(0, $this->move(['--phase' => 'resync', '--since' => now()->subDay()->toDateTimeString()]));
        $this->assertSame('0', $this->targetValue('company.likha.active'));
    }

    public function test_setup_twice_adds_nothing(): void
    {
        $this->likhaData();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $counts = fn () => [$this->tgt()->table('users')->count(), $this->tgt()->table('page_settings')->count(), $this->tgt()->table('app_settings')->where('key', 'not like', 'company_move.%')->count()];
        $first = $counts();
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $this->assertSame($first, $counts());
    }

    public function test_S_372_D_a_differing_setting_that_is_not_marked_stops_setup(): void
    {
        $this->likhaData();
        $this->setting($this->src(), 'some_new_switch', 'on');
        $this->setting($this->tgt(), 'some_new_switch', 'off');

        $out = $this->moveOutput(['--phase' => 'setup', '--target-is-copy' => true]);

        $this->assertStringContainsString('app_settings some_new_switch differs and is not marked in database/company_move/settings.php', $out);
        $this->assertSame('off', $this->targetValue('some_new_switch'));
        $this->assertSame(0, $this->tgt()->table('users')->where('id', '>', self::OFFSET)->count());
    }

    public function test_S_372_F_the_live_guard_and_no_write_to_the_source(): void
    {
        $this->likhaData();
        $sourceBefore = $this->src()->table('app_settings')->count() . '/' . $this->src()->table('users')->count();

        $this->assertStringContainsString('give --target-is-copy', $this->moveOutput(['--phase' => 'setup']));
        $this->assertStringContainsString('token does not match', $this->moveOutput(['--phase' => 'setup', '--confirm-live' => 'abc']));
        $this->tgt()->table('app_settings')->where('key', 'company_move.is_copy')->delete();
        $this->assertStringContainsString('no app_settings company_move.is_copy = 1', $this->moveOutput(['--phase' => 'setup', '--target-is-copy' => true]));
        $this->assertSame(0, $this->tgt()->table('users')->where('id', '>', self::OFFSET)->count());

        $token = (new \App\Support\CompanyMove\Planner(new \App\Support\CompanyMove\Context('likha')))->token();
        $this->assertStringContainsString('Setup done', $this->moveOutput(['--phase' => 'setup', '--confirm-live' => $token]));
        $this->assertSame($sourceBefore, $this->src()->table('app_settings')->count() . '/' . $this->src()->table('users')->count());
    }

    /**
     * Q2 (2026-12-13): setup writes the own-only row, so a per-company key Likha never saved reads its code default on the
     * target, not Incepxion's plain value; Incepxion still reads its own.
     */
    public function test_setup_writes_the_own_only_row_so_likha_reads_its_code_default(): void
    {
        $this->likhaData();
        $this->setting($this->tgt(), 'chatblast.paused', '1');
        $this->setting($this->tgt(), 'night_astra_time', '02:00');
        $this->setting($this->src(), 'night_astra_time', '03:30'); // saved on Likha's server: its own row

        $this->assertSame(0, $this->move(['--phase' => 'setup']));

        Company::flush();
        $this->assertSame('1', $this->targetValue('company.likha.settings.own_only'));
        $read = fn (string $k) => Company::as('likha', fn () => \App\Models\AppSetting::get($k, 'code default'));
        $this->assertSame('code default', $read('chatblast.paused'));
        $this->assertSame('03:30', $read('night_astra_time'));
        $this->assertSame('1', \App\Models\AppSetting::get('chatblast.paused', 'code default'));
        $this->assertSame('02:00', \App\Models\AppSetting::get('night_astra_time', 'code default'));
    }
}
