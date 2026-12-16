<?php

namespace Tests\Feature\Company\S368c\S2;

use App\Models\BotcakeMessage;
use App\Models\ChatblastCampaign;
use App\Services\Chatblast;
use App\Support\Company;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../../368b/A/TwoCompanies.php';

/**
 * Spec 368c slice 2, #4: `chatblast_campaigns.kind` is unique per company. Shop L is likha (the server's default, page id
 * 1001), Shop I is incepxion (2001). The two seeded sequences (in_transit, delivering) are likha's (host_scope NULL).
 */
class ChatblastKindCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const MIGRATION = 'database/migrations/2026_12_11_368210_widen_chatblast_campaigns_kind_unique.php';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
            self::MIGRATION,
        ]]);
        $this->travelTo('2026-10-18 09:00:00');
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
    }

    private function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    private function campaign(string $co, string $kind, array $over = []): ChatblastCampaign
    {
        return Company::as($co, fn () => ChatblastCampaign::create($over + [
            'kind' => $kind, 'name' => 'Seq ' . $kind . ' ' . $co, 'statuses' => ['In Transit'], 'pages' => null, 'window_days' => 10,
            'days' => [['Hi {name}']], 'requires_on_delivery' => false, 'mode' => 'manual', 'active' => true,
        ]));
    }

    private function message(string $page, string $waybill, string $kind, string $status = 'ready'): BotcakeMessage
    {
        return BotcakeMessage::create(['page_name' => $page, 'waybill' => $waybill, 'kind' => $kind, 'day' => 1, 'psid' => 'p-' . $waybill,
            'text' => 'Hi', 'status' => $status, 'is_test' => false, 'dedupe_key' => $waybill . '|' . $kind . '|1']);
    }

    private function signIn(string $co, string $email): void
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);
    }

    private function indexes(): array
    {
        return collect(Schema::getIndexes('chatblast_campaigns'))->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();
    }

    public function test_368c_4_each_company_has_its_own_kind_and_a_company_never_has_two(): void
    {
        $this->twoCompanies();
        $this->assertContains('chatblast_campaigns_kind_company_unique', $this->indexes());
        $this->assertNotContains('chatblast_campaigns_kind_unique', $this->indexes());

        // The seeded in_transit is likha's; incepxion can have its own.
        $mine = $this->campaign('incepxion', 'in_transit');
        $this->assertSame('incepxion', $mine->host_scope);
        $this->assertSame(2, ChatblastCampaign::withoutGlobalScopes()->where('kind', 'in_transit')->count());
        $this->assertSame($mine->id, Company::as('incepxion', fn () => app(Chatblast::class)->campaign('in_transit')->id));
        $this->assertNotSame($mine->id, Company::as('likha', fn () => app(Chatblast::class)->campaign('in_transit')->id));

        foreach (['likha', 'incepxion'] as $co) {
            try {
                $this->campaign($co, 'in_transit');
                $this->fail($co . ' got a second in_transit');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_368c_4_the_migration_is_safe_to_run_again_and_down_restores_the_old_index(): void
    {
        $m = $this->migration();
        $m->up(); // already migrated in setUp: a second run changes nothing
        $this->assertContains('chatblast_campaigns_kind_company_unique', $this->indexes());
        $this->assertSame(2, ChatblastCampaign::withoutGlobalScopes()->count());
        $this->assertSame([null, null], ChatblastCampaign::withoutGlobalScopes()->orderBy('id')->pluck('host_scope')->all(), 'no backfill: NULL is the default company');

        $m->down();
        $this->assertContains('chatblast_campaigns_kind_unique', $this->indexes());
        $this->assertNotContains('chatblast_campaigns_kind_company_unique', $this->indexes());
        $this->assertFalse(Schema::hasColumn('chatblast_campaigns', 'host_key'));
        $this->assertTrue(Schema::hasColumn('chatblast_campaigns', 'host_scope'), 'host_scope is 368a\'s');
        $m->up();
        $this->assertContains('chatblast_campaigns_kind_company_unique', $this->indexes());
    }

    public function test_368c_4_mysql_widens_the_index_in_one_alter(): void
    {
        $this->assertSame(
            'ALTER TABLE `chatblast_campaigns` DROP INDEX `chatblast_campaigns_kind_unique`, ADD UNIQUE `chatblast_campaigns_kind_company_unique` (`kind`, `host_key`)',
            $this->migration()->swapSql('chatblast_campaigns_kind_unique', 'chatblast_campaigns_kind_company_unique', ['kind', 'host_key'])
        );
        $source = file_get_contents(base_path(self::MIGRATION));
        $this->assertStringContainsString('SET SESSION lock_wait_timeout = 5', $source);
    }

    public function test_368c_4_turning_a_sequence_off_leaves_the_other_company_s_rows_of_the_same_kind(): void
    {
        $this->twoCompanies();
        $mine = $this->campaign('incepxion', 'in_transit');
        $theirs = $this->message('Shop L', 'WB-L', 'in_transit', 'queued');
        $own = $this->message('Shop I', 'WB-I', 'in_transit', 'queued');

        $this->signIn('incepxion', 'i@example.test');
        $this->postJson('/chatblast/sequence/' . $mine->id, ['active' => false])->assertOk();

        $this->assertSame('skipped', $own->fresh()->status);
        $this->assertSame('queued', $theirs->fresh()->status);
        $this->assertNotNull($theirs->fresh()->dedupe_key);
    }

    public function test_368c_4_a_sequence_with_messages_is_judged_by_the_company_s_own_rows(): void
    {
        $this->twoCompanies();
        $mine = $this->campaign('incepxion', 'in_transit');
        $this->message('Shop L', 'WB-L', 'in_transit', 'sent');

        $this->signIn('incepxion', 'i@example.test');
        $this->deleteJson('/chatblast/sequence/' . $mine->id)->assertOk();
        $this->assertNull(ChatblastCampaign::withoutGlobalScopes()->find($mine->id));
        $this->assertSame(1, ChatblastCampaign::withoutGlobalScopes()->where('kind', 'in_transit')->count(), 'likha\'s seeded sequence stays');
    }

    public function test_368c_4_a_company_s_build_never_skips_the_other_company_s_rows_of_the_same_kind(): void
    {
        $this->twoCompanies();
        $this->campaign('incepxion', 'in_transit', ['pages' => ['Shop I']]);
        $theirs = $this->message('Shop L', 'WB-L', 'in_transit', 'ready');
        $stale = $this->message('Shop I', 'WB-I', 'in_transit', 'ready'); // no order and no J&T status: skipped by its own build

        Company::as('incepxion', fn () => app(Chatblast::class)->build());

        $this->assertSame('ready', $theirs->fresh()->status);
        $this->assertSame('skipped', $stale->fresh()->status);
    }

    public function test_368c_4_one_company_runs_today_s_sql(): void
    {
        $c = ChatblastCampaign::where('kind', 'in_transit')->first();
        $this->message('Shop L', 'WB-L', 'in_transit', 'queued');
        $this->signIn('likha', 'l@example.test');

        DB::enableQueryLog();
        $this->postJson('/chatblast/sequence/' . $c->id, ['active' => false])->assertOk();
        $this->deleteJson('/chatblast/sequence/' . $c->id)->assertStatus(422);
        app(Chatblast::class)->build();
        $sql = array_column(DB::getQueryLog(), 'query');

        $this->assertContains('update "botcake_messages" set "status" = ?, "reason" = ?, "dedupe_key" = ?, "updated_at" = ? where "kind" = ? and "status" = ?', $sql);
        $this->assertContains('select exists(select * from "botcake_messages" where "kind" = ?) as "exists"', $sql);
        // Spec 402: skipStale reads one status at a time, kind and status first (the (kind, status, is_test) index).
        $this->assertContains('select "id", "waybill", "page_name", "status", "macro_output_id", "created_at" from "botcake_messages" where "kind" = ? and "status" = ? and "is_test" = ? and "id" is not null order by "id" asc limit 500', $sql);
        $this->assertContains('select * from "botcake_messages" where "kind" = ? and "is_test" = ? and "status" in (?, ?) and "id" is not null order by "id" asc limit 500', $sql);
        $byKind = array_filter($sql, fn ($q) => str_contains($q, 'from "botcake_messages" where "kind"') || str_starts_with($q, 'update "botcake_messages"'));
        $this->assertNotEmpty($byKind);
        foreach ($byKind as $q) $this->assertDoesNotMatchRegularExpression('/"page_name" (not )?in |1 = 0/', $q);
        $all = implode("\n", $sql);
        $this->assertStringNotContainsString('host_scope', $all);
        $this->assertStringNotContainsString('host_key', $all);
    }
}
