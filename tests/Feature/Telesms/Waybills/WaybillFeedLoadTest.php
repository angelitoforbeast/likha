<?php

namespace Tests\Feature\Telesms\Waybills;

use App\Services\Telesms\WaybillFeed;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/WaybillFeedTestCase.php';

/** S-422.5: the read goes through an index in (updated_at, id) order; the feed puts nothing on the queues. */
class WaybillFeedLoadTest extends WaybillFeedTestCase
{
    public function test_S_422_5_every_read_uses_the_host_updated_index_in_order_without_a_sort(): void
    {
        $this->twoCompanies();
        $feed = app(WaybillFeed::class);
        $plans = [];
        foreach (['likha', 'incepxion'] as $co) {
            Company::as($co, function () use ($feed, &$plans, $co) {
                foreach ($feed->queries('2026-12-01 00:00:00', 42, '2026-12-17 09:58:00', 500) as $i => $q) {
                    $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $q->toSql(), $q->getBindings()))->pluck('detail')->implode(' | ');
                    $plans[$co . '#' . $i] = $plan;
                }
            });
        }
        fwrite(STDERR, "\nEXPLAIN QUERY PLAN (sqlite):\n" . implode("\n", array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($plans), $plans)) . "\n");

        $this->assertCount(6 + 2, $plans, 'default company: NULL, blank and its tag, two reads each; another company: its tag, two reads');
        foreach ($plans as $k => $plan) {
            $this->assertStringContainsString('USING INDEX ' . WaybillFeed::INDEX, $plan, $k);
            $this->assertStringNotContainsString('TEMP B-TREE', $plan, $k . ': no sort');
        }
    }

    public function test_S_422_5_the_index_migration_builds_online_on_mysql_and_twice_is_harmless(): void
    {
        $m = require base_path(self::INDEX_MIGRATION);
        $this->assertSame('CREATE INDEX `idx_from_jnts_host_updated` ON `from_jnts` (`host_scope`, `updated_at`, `id`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $m->up();
        $this->assertContains(WaybillFeed::INDEX, array_column(DB::select('PRAGMA index_list(from_jnts)'), 'name'));
        $m->down();
        $this->assertNotContains(WaybillFeed::INDEX, array_column(DB::select('PRAGMA index_list(from_jnts)'), 'name'));
    }

    public function test_S_422_5_without_the_index_nothing_is_read_or_sent_and_the_page_says_why(): void
    {
        (require base_path(self::INDEX_MIGRATION))->down();
        $this->turnOn();
        $this->jnt('WB-1', '2026-12-10 08:00:00');

        $this->sendRun();

        $this->assertSame([], $this->posts());
        $this->assertStringContainsString(WaybillFeed::INDEX, $this->state()['last_error']['reason']);
    }

    public function test_S_422_5_the_feed_puts_no_job_on_any_queue(): void
    {
        Queue::fake();
        $this->turnOn();
        for ($i = 1; $i <= 30; $i++) $this->jnt('WB-' . $i, '2026-12-10 08:00:00');

        $this->sendRun();

        $this->assertCount(30, $this->sentWaybills());
        Queue::assertNothingPushed();
    }
}
