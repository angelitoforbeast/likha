<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\ReplyCursor;
use App\Services\SiteRead\ReplyRows;
use App\Services\SiteRead\SiteReadSigning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 360 P1 "Replies scoped": only the listed Pages' rows, on every page of the walk; the cursor is bound to the list;
 * the status filter combines; unknown and unstorable ids are ignored; the page ids are bound as integers.
 */
class SiteReadRepliesScopedTest extends SiteReadTestCase
{
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->page('Page A', '1001');
        $this->page('Page B', '1002');
        $this->page('Page C', '1003');
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'chatbot_replies')) $this->queries[] = $q;
        });
    }

    /** Rows of three Pages interleaved through the day, ids rising with time; status cycles sent, failed, skipped. */
    private function seedPages(int $perPage, string $day = '2026-12-05'): void
    {
        $statuses = ['sent', 'failed', 'skipped'];
        for ($i = 0; $i < $perPage; $i++) {
            foreach (['1001', '1002', '1003'] as $j => $page) {
                $this->reply(['page_id' => (int) $page, 'status' => $statuses[$i % 3], 'sent_at' => $day . ' ' . gmdate('H:i:s', $i * 60 + $j),
                    'content' => json_encode([['type' => 'text', 'text' => 'page ' . $page . ' row ' . $i]])]);
            }
        }
    }

    private function walk(string $query, array $o = []): array
    {
        $rows = [];
        $cursor = null;
        $n = 0;
        do {
            $data = $this->okData($this->read('replies', $query . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : ''), $o));
            $rows = array_merge($rows, $data['rows']);
            $cursor = $data['next'];
        } while ($cursor !== null && ++$n < 20);

        return $rows;
    }

    #[DataProvider('sites')]
    public function test_360_only_the_listed_pages_rows_appear_on_every_page_of_the_walk(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(125);
        $rows = $this->walk('date=2026-12-05&pages=1001%2C1003');
        $this->assertCount(250, $rows);
        $pages = array_values(array_unique(array_column($rows, 'page')));
        sort($pages);
        $this->assertSame(['Page A', 'Page C'], $pages);
        foreach ($rows as $r) {
            $this->assertContains($r['page'], ['Page A', 'Page C']);
            $this->assertStringNotContainsString('page 1002', $r['text']);
        }
        $this->assertSame(250, count(array_unique(array_column($rows, 'text'))), 'no row twice');

        // One Page; the status filter combines with the list.
        $rows = $this->walk('date=2026-12-05&pages=1002&status=failed');
        $this->assertCount(42, $rows);
        foreach ($rows as $r) {
            $this->assertSame('Page B', $r['page']);
            $this->assertSame('failed', $r['status']);
        }
    }

    #[DataProvider('sites')]
    public function test_360_unknown_and_unstorable_ids_are_ignored_and_reveal_nothing(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(5);
        $only = $this->okData($this->read('replies', 'date=2026-12-05&pages=1001'));
        $with = $this->okData($this->read('replies', 'date=2026-12-05&pages=' . rawurlencode('1001,5555,9223372036854775808,99999999999999999999')));
        $this->assertSame($only, $with);
        $this->assertCount(5, $only['rows']);
        // A list of only unknown or unstorable ids answers like a Page with no rows; ids above PHP_INT_MAX cause no query.
        $empty = $this->okData($this->read('replies', 'date=2026-12-05&pages=5555'));
        $this->assertSame(['rows' => [], 'next' => null], $empty);
        $this->queries = [];
        $this->assertSame(['rows' => [], 'next' => null], $this->okData($this->read('replies', 'date=2026-12-05&pages=' . rawurlencode('9223372036854775808,99999999999999999999'))));
        $this->assertSame([], $this->queries);
    }

    #[DataProvider('sites')]
    public function test_360_page_ids_are_bound_as_integers_and_large_ids_stay_apart(string $site): void
    {
        $this->onSite($site);
        // Two 17-digit ids above 2^53 that a DOUBLE comparison can't tell apart.
        $a = '72057594037927937';
        $b = '72057594037927936';
        $this->page('Big A', $a);
        $this->page('Big B', $b);
        $this->reply(['page_id' => (int) $a, 'sent_at' => '2026-12-05 08:00:00', 'content' => json_encode([['type' => 'text', 'text' => 'from big A']])]);
        $this->reply(['page_id' => (int) $b, 'sent_at' => '2026-12-05 08:00:01', 'content' => json_encode([['type' => 'text', 'text' => 'from big B']])]);
        $this->queries = [];
        $rows = $this->okData($this->read('replies', 'date=2026-12-05&pages=' . $a))['rows'];
        $this->assertSame(['from big A'], array_column($rows, 'text'));
        // The two data statements (schema checks name the table too, and read no rows).
        $reads = array_values(array_filter($this->queries, fn ($q) => !str_contains($q->sql, 'sqlite_master') && !str_contains($q->sql, 'pragma_table')));
        $this->assertCount(2, $reads);
        foreach ($reads as $q) {
            $this->assertStringContainsString('"page_id" in', strtolower(str_replace('`', '"', $q->sql)));
            $this->assertContains((int) $a, $q->bindings, 'the page id is bound as an int');
            $this->assertNotContains($a, $q->bindings, 'never as a string');
        }
        // MySQL estimates 200 or more IN ranges from index statistics (eq_range_index_dive_limit) and then picked an
        // index that read every day of the listed Pages; the day's bounds name the (page_id, sent_at) index instead.
        $this->assertStringContainsString('indexed by ' . ReplyRows::PAGE_INDEX, strtolower($reads[0]->sql));
        $this->assertStringNotContainsString('indexed by', strtolower($reads[1]->sql), 'the page statement is left to the planner');
        $this->queries = [];
        $this->okData($this->read('replies', 'date=2026-12-05'));
        foreach ($this->queries as $q) $this->assertStringNotContainsString('indexed by', strtolower($q->sql), 'a read without a list is as in 357');
    }

    public function test_360_the_named_index_is_the_page_and_day_index_of_the_migrations(): void
    {
        $this->assertSame('chatbot_replies_page_id_sent_at_index', ReplyRows::PAGE_INDEX);
        $found = array_values(array_filter(Schema::getIndexes('chatbot_replies'), fn ($i) => $i['name'] === ReplyRows::PAGE_INDEX));
        $this->assertCount(1, $found);
        $this->assertSame(['page_id', 'sent_at'], $found[0]['columns']);
    }

    #[DataProvider('sites')]
    public function test_360_without_the_named_index_the_read_still_answers_the_same_rows(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(40);
        $before = $this->walk('date=2026-12-05&status=failed&pages=1001%2C1003');
        Schema::table('chatbot_replies', fn ($t) => $t->dropIndex(ReplyRows::PAGE_INDEX));
        $this->queries = [];
        $after = $this->walk('date=2026-12-05&status=failed&pages=1001%2C1003');
        $this->assertSame($before, $after);
        $this->assertCount(26, $after);
        $pages = array_values(array_unique(array_column($after, 'page')));
        sort($pages);
        $this->assertSame(['Page A', 'Page C'], $pages);
    }

    #[DataProvider('sites')]
    public function test_360_a_cursor_only_works_with_the_same_page_list(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(120);
        $first = $this->okData($this->read('replies', 'date=2026-12-05&pages=1001%2C1002'));
        $cursor = $first['next'];
        $this->assertNotNull($cursor);
        $this->assertLessThanOrEqual(ReplyCursor::MAX_LENGTH, strlen($cursor));
        $plain = $this->okData($this->read('replies', 'date=2026-12-05'))['next'];

        $this->okData($this->read('replies', 'date=2026-12-05&pages=1001%2C1002&cursor=' . rawurlencode($cursor)));
        foreach (['date=2026-12-05&pages=1001%2C1003&cursor=' . rawurlencode($cursor) => 'other list',
            'date=2026-12-05&pages=1001&cursor=' . rawurlencode($cursor) => 'shorter list',
            'date=2026-12-05&cursor=' . rawurlencode($cursor) => 'list cursor without a list',
            'date=2026-12-05&pages=1001%2C1002&cursor=' . rawurlencode($plain) => 'whole-site cursor with a list'] as $q => $why) {
            $this->queries = [];
            $this->assertError($this->read('replies', $q), 422, 'filters');
            $this->assertSame([], $this->queries, $why);
        }
        // The whole-site cursor still pages a whole-site read.
        $this->okData($this->read('replies', 'date=2026-12-05&cursor=' . rawurlencode($plain)));
    }

    #[DataProvider('sites')]
    public function test_360_a_cursor_issued_before_this_change_works_only_without_a_list(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(120);
        $k = SiteReadSigning::cursorKey(SiteReadSigning::key(self::SECRET));
        // The 357 payload, without the page-list field.
        $payload = rtrim(strtr(base64_encode(json_encode(['v' => 1, 's' => $site, 'g' => 'forbeast', 'a' => '42', 'd' => '2026-12-05', 'st' => '',
            'u' => 100000, 'l' => 200, 'e' => now()->getTimestamp() + 600])), '+/', '-_'), '=');
        $old = $payload . '.' . hash_hmac('sha256', $payload, $k);
        $this->okData($this->read('replies', 'date=2026-12-05&cursor=' . rawurlencode($old)));
        $this->assertError($this->read('replies', 'date=2026-12-05&pages=1001&cursor=' . rawurlencode($old)), 422, 'filters');
    }

    #[DataProvider('sites')]
    public function test_360_the_longest_request_fits_the_request_line_budget(string $site): void
    {
        $this->onSite($site);
        $this->seedPages(40);
        $ids = [];
        for ($i = 0; $i < \App\Services\SiteRead\PageList::MAX; $i++) $ids[] = '1' . str_pad((string) $i, 19, '0', STR_PAD_LEFT);
        $ids[0] = '1001';
        $ids[1] = '1002';
        usort($ids, fn ($x, $y) => [strlen($x), $x] <=> [strlen($y), $y]);
        $pages = implode('%2C', $ids);
        $data = $this->okData($this->read('replies', 'date=2026-12-05&status=sent&pages=' . $pages));
        $this->assertNotEmpty($data['rows']);
        $this->seedPages(120, '2026-12-04');
        $next = $this->okData($this->read('replies', 'date=2026-12-04&status=skipped&pages=' . $pages))['next'];
        $this->assertNull($next, '80 skipped rows of A and B: one page');
        $next = $this->okData($this->read('replies', 'date=2026-12-04&pages=' . $pages))['next'];
        $line = 'GET /api/gateway/site/reads/replies?date=2026-12-04&status=skipped&cursor=' . str_repeat('x', \App\Services\SiteRead\ReplyCursor::MAX_LENGTH) . '&pages=' . $pages . ' HTTP/1.1';
        // Amendment 360-1: nginx's default is one 8 KB buffer for the request line; 200 ids of 20 digits stay well inside it.
        $this->assertLessThan(5800, strlen($line));
        $this->assertNotNull($next);
        $this->okData($this->read('replies', 'date=2026-12-04&pages=' . $pages . '&cursor=' . rawurlencode($next)));
    }
}
