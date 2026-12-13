<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ForbeastWatch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3: the minute's standby prune (chatbot:forbeast-watch) runs once per company, each run reading
 * only its company's pages; together they prune what one run pruned before. S-368b.4: one company, one query as today.
 */
class ForbeastWatchCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->travelTo('2026-11-29 12:00:00');
        foreach (['1001', '2001'] as $id) {
            foreach (['2026-11-29 10:00:00' => true, '2026-11-29 11:59:00' => true, '2026-11-29 10:00:01' => false] as $at => $standby) {
                DB::table('botcake_chats')->insert(['page_id' => $id, 'page_name' => 'x', 'psid' => '7001', 'received_at' => $at,
                    'payload' => json_encode($standby ? ['_standby' => true] : ['message' => 'hi'])]);
            }
        }
    }

    public function test_S_368b_3_each_company_run_reads_its_own_pages(): void
    {
        $this->twoCompanies();
        DB::enableQueryLog();
        $this->assertSame(2, app(ForbeastWatch::class)->prune());
        $selects = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_starts_with($q['query'], 'select "id" from "botcake_chats"')));

        $this->assertCount(2, $selects);
        $this->assertStringContainsString('"page_id" not in (?)', $selects[0]['query']);
        $this->assertContains('2001', $selects[0]['bindings']);
        $this->assertStringContainsString('"page_id" in (?)', $selects[1]['query']);
        $this->assertContains('2001', $selects[1]['bindings']);
        $this->assertSame(4, DB::table('botcake_chats')->count()); // the fresh standby and the real chats stay, both companies
    }

    public function test_S_368b_4_one_company_prunes_with_one_query(): void
    {
        DB::enableQueryLog();
        $this->assertSame(2, app(ForbeastWatch::class)->prune());
        $selects = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_starts_with($q['query'], 'select "id" from "botcake_chats"')));
        $this->assertCount(1, $selects);
        $this->assertStringNotContainsString('page_id', $selects[0]['query']);
    }
}
