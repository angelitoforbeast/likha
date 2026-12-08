<?php

namespace Tests\Feature\Chatblast;

use App\Services\ChatblastSender;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Chatblast\Legacy\ChatblastHistoryBefore362;
use Tests\Feature\Chatblast\Support\HistoryFixture362;

/**
 * Spec 362: History with Page = All no longer runs one query whose OR over sent_at and updated_at leaves MySQL no
 * index. Each date column gets its own query (sent on sent_at, the other History statuses on updated_at), and the
 * page shows exactly what it showed before: the old queries (Legacy\ChatblastHistoryBefore362) and the controller are
 * run side by side on the same rows (HistoryFixture362). The timing on a table of production size is in
 * ChatblastHistoryPerfTest (MySQL, opt-in).
 */
class ChatblastHistoryAllPagesTest extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->user());
        $this->travelTo(HistoryFixture362::NOW);
    }

    /** CH1 E (and CH2): counts, total, page and the listed rows in order are the old ones, for every filter. */
    public function test_CH1_E_history_shows_exactly_what_the_old_queries_showed(): void
    {
        $this->assertSame(2772, HistoryFixture362::seed());
        $old = new ChatblastHistoryBefore362();
        $nonEmpty = 0;
        foreach (HistoryFixture362::listQueries() as $query) {
            $want = $old->list(Request::create('/chatblast/list', 'GET', $query));
            $got = $this->getJson('/chatblast/list?' . http_build_query($query))->assertOk();
            $label = json_encode($query);
            $this->assertSame($want['counts'], $got->json('counts'), "counts $label");
            $this->assertSame($want['total'], $got->json('total'), "total $label");
            $this->assertSame($want['page'], $got->json('page'), "page $label");
            $this->assertSame($want['ids'], array_column($got->json('rows'), 'id'), "rows $label");
            if ($want['ids'] !== []) $nonEmpty++;
        }
        // The fixture really reaches the cases: most lists have rows, and the Sent chip of the main range has four pages.
        $this->assertGreaterThan(150, $nonEmpty);
        $main = $old->list(Request::create('/chatblast/list', 'GET', ['view' => 'history'] + HistoryFixture362::MAIN));
        $this->assertSame(324, $main['total']);
        $this->assertSame(['failed', 'field_mismatch', 'no_config', 'no_psid', 'sent', 'skipped', 'unknown'], array_keys($main['counts']));
    }

    /** CH1 E: the grouped rows (status, sequence, page) are the old ones cell by cell: each page and sequence alone. */
    public function test_CH1_E_counts_per_status_sequence_and_page_are_the_old_ones(): void
    {
        HistoryFixture362::seed();
        $old = new ChatblastHistoryBefore362();
        $cells = [];
        foreach (HistoryFixture362::PAGES as $page) {
            foreach (HistoryFixture362::KINDS as $kind) {
                $query = ['view' => 'history', 'page' => $page, 'kind' => $kind] + HistoryFixture362::MAIN;
                $counts = $this->getJson('/chatblast/list?' . http_build_query($query))->assertOk()->json('counts');
                foreach ($counts as $status => $n) $cells[] = [$status, $kind, $page, $n];
            }
        }
        sort($cells);
        $this->assertSame($old->list(Request::create('/chatblast/list', 'GET', ['view' => 'history'] + HistoryFixture362::MAIN))['grouped'], $cells);
    }

    /** "Retry failed" uses the same History filter: it hands the sender the same rows as before. */
    public function test_CH1_E_retry_failed_queues_the_same_rows_as_before(): void
    {
        HistoryFixture362::seed();
        $old = new ChatblastHistoryBefore362();
        foreach ([HistoryFixture362::MAIN, HistoryFixture362::MAIN + ['page' => 'Page B', 'kind' => 'delivering'], [], HistoryFixture362::MAIN + ['q' => 'Buyer']] as $filter) {
            $want = $old->retryIds(Request::create('/chatblast/retry-failed', 'POST', $filter));
            $got = [];
            $this->mock(ChatblastSender::class, function ($m) use (&$got) {
                $m->shouldReceive('paused')->andReturn(false);
                $m->shouldReceive('queue')->andReturnUsing(function (array $ids) use (&$got) { array_push($got, ...$ids); return count($ids); });
            });
            $this->postJson('/chatblast/retry-failed', $filter)->assertOk()->assertJsonPath('queued', count($want));
            sort($want);
            sort($got);
            $this->assertSame($want, $got, json_encode($filter));
        }
        $this->assertNotEmpty($want ?? []);
    }

    /**
     * CH1: no History query reads both date columns or compares status with <>, the shape that left MySQL no index
     * (Page = All, every chip). Each date column is read with its own status list.
     */
    public function test_CH1_each_history_query_reads_one_date_column_with_an_explicit_status_list(): void
    {
        HistoryFixture362::seed();
        foreach (HistoryFixture362::CHIPS as $chip) {
            $sql = $this->botcakeQueries(fn () => $this->getJson('/chatblast/list?' . http_build_query(['view' => 'history', 'status' => $chip] + HistoryFixture362::MAIN))->assertOk());
            $this->assertNotEmpty($sql);
            foreach ($sql as $s) {
                $this->assertStringNotContainsString('<>', $s);
                // A UNION ALL has one date column per part.
                foreach (preg_split('/\bunion all\b/i', $s) as $part) {
                    $this->assertFalse(str_contains($part, '"sent_at" between') && str_contains($part, '"updated_at" between'), $part);
                }
            }
        }
        $sql = $this->botcakeQueries(fn () => $this->postJson('/chatblast/retry-failed', HistoryFixture362::MAIN)->assertOk());
        foreach ($sql as $s) $this->assertStringNotContainsString('"sent_at" between', $s);
    }

    /** The light poll (every 4 s) still runs no count. */
    public function test_the_light_poll_runs_no_count(): void
    {
        HistoryFixture362::seed();
        $sql = $this->botcakeQueries(fn () => $this->getJson('/chatblast/list?' . http_build_query(['view' => 'history', 'light' => '1'] + HistoryFixture362::MAIN))
            ->assertOk()->assertJsonPath('counts', null)->assertJsonPath('total', null));
        // (The sending state's small counts of queued and last-hour sends run on every poll, as before.)
        foreach ($sql as $s) $this->assertStringNotContainsStringIgnoringCase('group by', $s);
        $this->assertNotEmpty(array_filter($sql, fn ($s) => str_contains($s, 'limit 100')), 'the rows are still read');
    }

    /** The SQL of every botcake_messages query $fn runs. */
    private function botcakeQueries(callable $fn): array
    {
        $sql = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$sql) {
            if (str_contains($q->sql, 'botcake_messages')) $sql[] = $q->sql;
        });
        $fn();
        DB::flushQueryLog();

        return $sql;
    }
}
