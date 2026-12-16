<?php

namespace Tests\Feature\Company415;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Services\CompanyIsolation\SharedRows;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';

/**
 * Spec 415: the migration's company of the old rows (SharedRows::tagAll). One active company (every server today): only
 * the columns and indexes, no row read or written. Two or more: each row goes to the company that uses it; a sequence
 * used by several companies stays with one and is shared with the others, with its counts reported.
 */
class SharedRowsTagTest extends JntCompanyTestCase
{
    private function seedRows(): array
    {
        $now = now();
        $id = [];
        foreach (['onlyI', 'both', 'onlyL', 'none', 'flowI', 'twoOthers'] as $n) {
            $id[$n] = DB::table('chatbot_sequences')->insertGetId(['name' => $n, 'created_at' => $now, 'updated_at' => $now]);
        }
        $sub = fn (string $seq, int $page, int $psid, string $status = 'active') => DB::table('chatbot_sequence_subscriptions')->insert(['sequence_id' => $id[$seq],
            'page_id' => $page, 'psid' => $psid, 'status' => $status, 'current_step' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $sub('onlyI', 2001, 1);
        $sub('onlyI', 2001, 2, 'completed');
        $sub('both', 1001, 3);
        $sub('both', 2001, 4);
        $sub('both', 2001, 5);
        $sub('onlyL', 1001, 6);
        $sub('twoOthers', 2001, 7);
        $sub('twoOthers', 2001, 8);
        $sub('twoOthers', 3001, 9);
        // A flow on Shop I names sequence flowI (no subscriber yet).
        $flow = DB::table('chatbot_flows')->insertGetId(['name' => 'F', 'graph' => json_encode(['nodes' => [['data' => ['sequence_id' => $id['flowI']]]]]), 'created_at' => $now, 'updated_at' => $now]);
        PageSetting::create(['page_name' => 'Shop I', 'provider' => 'chatbot', 'key' => 'flow_id', 'value' => (string) $flow, 'active' => true]);

        foreach (['mL', 'mI', 'mBoth', 'mNone'] as $n) {
            $id[$n] = DB::table('chatblast_messages')->insertGetId(['name' => $n, 'versions' => '["x"]', 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ([[null, ['mL', 'mBoth']], ['incepxion', ['mI', 'mBoth']]] as $i => [$host, $msgs]) {
            DB::table('chatblast_campaigns')->insert(['kind' => 'tag' . $i, 'name' => 'C' . $i, 'statuses' => '[]', 'window_days' => 1, 'days' => '[]',
                'step_messages' => json_encode(array_map(fn ($m) => $id[$m], $msgs)), 'host_scope' => $host, 'created_at' => $now, 'updated_at' => $now]);
        }

        $users = [];
        foreach (['likha', 'incepxion'] as $co) {
            $u = \App\Models\User::create(['name' => $co, 'email' => "tag.{$co}@example.test", 'password' => 'secret-password']);
            \App\Models\AppSetting::set(Company::USER_PREFIX . $u->id, $co);
            $users[$co] = $u->id;
        }
        Company::flush();
        foreach (['aL', 'aI', 'aBoth'] as $n) {
            $id[$n] = DB::table('br_agents')->insertGetId(['handle' => strtoupper($n), 'display_name' => $n, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (['likha' => ['aL', 'aBoth'], 'incepxion' => ['aI', 'aBoth']] as $co => $agents) {
            $p = DB::table('br_projects')->insertGetId(['user_id' => $users[$co], 'name' => 'p', 'created_at' => $now, 'updated_at' => $now]);
            $m = DB::table('br_meetings')->insertGetId(['uuid' => 'u-' . $co, 'project_id' => $p, 'user_id' => $users[$co], 'title' => 't', 'objective' => 'o', 'created_at' => $now, 'updated_at' => $now]);
            foreach ($agents as $a) DB::table('br_meeting_agents')->insert(['meeting_id' => $m, 'agent_id' => $id[$a], 'role_type' => 'contributor']);
        }
        foreach (['gI' => ['aI'], 'gMixed' => ['aI', 'aL'], 'gEmpty' => []] as $n => $agents) {
            $id[$n] = DB::table('br_groups')->insertGetId(['name' => $n, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($agents as $a) DB::table('br_group_agents')->insert(['group_id' => $id[$n], 'agent_id' => $id[$a]]);
        }

        return $id;
    }

    private function host(string $table, int $id): ?string
    {
        return DB::table($table)->where('id', $id)->value('host_scope');
    }

    public function test_one_company_reads_and_writes_nothing(): void
    {
        \Tests\Feature\Company\ActiveCompanies::activate('incepxion');
        $id = $this->seedRows();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault();
        DB::table('page_settings')->where('provider', Company::PROVIDER)->delete();
        DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->delete();
        Company::flush();
        $this->assertTrue(Company::single());
        $this->assertSame(['sequences' => [], 'messages' => [], 'agents' => [], 'groups' => []], SharedRows::tagAll());
        foreach (['chatbot_sequences', 'chatblast_messages', 'br_agents', 'br_groups'] as $t) {
            $this->assertSame(0, DB::table($t)->whereNotNull('host_scope')->count(), $t);
        }
        $this->assertNull(DB::table('app_settings')->where('key', SharedRows::SEQUENCES_SHARED)->value('value'));
    }

    public function test_two_companies_tag_each_row_by_its_use_and_share_the_rest(): void
    {
        $this->twoCompanies();
        foreach (['Shop L' => '1001', 'Shop I' => '2001', 'Shop X' => '3001'] as $page => $pid) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $pid, 'active' => true]);
        }
        DB::table('app_settings')->updateOrInsert(['key' => 'company.third.name'], ['value' => 'Third']);
        Company::flush();
        $this->pageOf('Shop X', 'third');
        \Tests\Feature\Company\ActiveCompanies::activate('third');
        BotcakeChat::forgetPageMap();
        Company::flush();
        $id = $this->seedRows();

        $report = SharedRows::tagAll();

        // Sequences.
        $this->assertSame('incepxion', $this->host('chatbot_sequences', $id['onlyI']));
        $this->assertSame('incepxion', $this->host('chatbot_sequences', $id['flowI']));
        $this->assertNull($this->host('chatbot_sequences', $id['both']));
        $this->assertNull($this->host('chatbot_sequences', $id['onlyL']));
        $this->assertNull($this->host('chatbot_sequences', $id['none']));
        $this->assertSame('incepxion', $this->host('chatbot_sequences', $id['twoOthers'])); // most subscribers
        $this->assertSame(['incepxion' => [$id['both']], 'third' => [$id['twoOthers']]], SharedRows::sharedSequences());
        $both = collect($report['sequences'])->firstWhere('id', $id['both']);
        $this->assertSame('likha', $both['owner']);
        $this->assertSame(['incepxion'], $both['shared_with']);
        $this->assertSame(['subscribers' => 2, 'active' => 2, 'flows' => 0, 'address' => false], $both['companies']['incepxion']);
        $this->assertSame(1, $both['companies']['likha']['subscribers']);

        // Messages, agents, groups.
        $this->assertNull($this->host('chatblast_messages', $id['mL']));
        $this->assertSame('incepxion', $this->host('chatblast_messages', $id['mI']));
        $this->assertNull($this->host('chatblast_messages', $id['mBoth']));
        $this->assertNull($this->host('chatblast_messages', $id['mNone']));
        $this->assertSame('incepxion', $this->host('br_agents', $id['aI']));
        $this->assertNull($this->host('br_agents', $id['aL']));
        $this->assertNull($this->host('br_agents', $id['aBoth']));
        $this->assertSame('incepxion', $this->host('br_groups', $id['gI']));
        $this->assertNull($this->host('br_groups', $id['gMixed']));
        $this->assertNull($this->host('br_groups', $id['gEmpty']));

        // A second run changes nothing; the report command reads only.
        SharedRows::tagAll();
        $this->assertSame(['incepxion' => [$id['both']], 'third' => [$id['twoOthers']]], SharedRows::sharedSequences());
        $this->artisan('company:shared-rows')->expectsOutputToContain('both')->assertSuccessful();
    }

    public function test_the_migration_adds_the_columns_and_makes_names_unique_per_company(): void
    {
        $m = require base_path('database/migrations/2026_12_17_415000_add_host_scope_to_shared_company_tables.php');
        foreach ($m::TABLES as $table => $unique) {
            $this->assertTrue(Schema::hasColumn($table, 'host_scope'), $table);
            if ($unique === null) continue;
            $this->assertFalse(Schema::hasIndex($table, "{$table}_{$unique}_unique"), $table);
            $this->assertTrue(Schema::hasIndex($table, "{$table}_{$unique}_host_unique"), $table);
        }
        $m->up(); // a second run changes nothing
        $this->assertSame('ALTER TABLE `chatbot_sequences` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addSql('chatbot_sequences'));
        $this->assertSame('ALTER TABLE `br_agents` DROP INDEX `br_agents_handle_unique`, ADD UNIQUE INDEX `br_agents_handle_host_unique` (`handle`, `host_scope`), ALGORITHM=INPLACE, LOCK=NONE',
            $m->uniqueSql('br_agents', 'handle'));
        // The same name in two companies; twice in one company is refused.
        DB::table('chatbot_sequences')->insert(['name' => 'Same', 'host_scope' => 'incepxion']);
        DB::table('chatbot_sequences')->insert(['name' => 'Same', 'host_scope' => null]);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('chatbot_sequences')->insert(['name' => 'Same', 'host_scope' => 'incepxion']);
    }

    public function test_down_refuses_while_a_row_carries_a_company(): void
    {
        DB::table('br_groups')->insert(['name' => 'g', 'host_scope' => 'incepxion']);
        $m = require base_path('database/migrations/2026_12_17_415000_add_host_scope_to_shared_company_tables.php');
        $this->expectException(\RuntimeException::class);
        $m->down();
    }
}
