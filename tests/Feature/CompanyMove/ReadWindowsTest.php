<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Specials;
use App\Support\CompanyMove\Windows;
use Illuminate\Database\QueryException;

/**
 * Spec 372, read windows: a source read that runs past the 15 s cap (MySQL error 3024) is read again in half the window,
 * down to 5,000 ids, and the window grows back after 3 reads in a row that finish. The rehearsal (a cold RDS copy) hit
 * 3024 on `select distinct page_id from chatbot_replies where id between 1 and 1000000`.
 */
class ReadWindowsTest extends MoveTestCase
{
    /** @var array<int, int> the window of every chatbot_replies read that finished */
    private array $sizes = [];

    /** @var array<int, int> the window of every chatbot_replies read that was refused */
    private array $refused = [];

    /** Source ids spread over 2.1 million (sparse, so the test stays small), each with its own page id. */
    private const IDS = [1, 4999, 5000, 250000, 999999, 1000000, 1000001, 1500000, 1999999, 2000000, 2000001, 2100000];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::IDS as $i => $id) {
            $this->src()->table('chatbot_replies')->insert(['id' => $id, 'page_id' => 7000 + $i, 'psid' => 1, 'status' => 'sent', 'sent_at' => now()]);
        }
        // a second row with an already-seen page id: the result lists each value once
        $this->src()->table('chatbot_replies')->insert(['id' => 1200000, 'page_id' => 7000, 'psid' => 2, 'status' => 'sent', 'sent_at' => now()]);
    }

    /** The source answers 3024 (as MySQL with max_execution_time) to every chatbot_replies id window above $max ids. */
    private function capAbove(int $max): void
    {
        $this->src()->beforeExecuting(function (string $sql, array $bindings) use ($max) {
            if (!str_contains($sql, 'chatbot_replies') || !str_contains($sql, 'between')) return;
            $size = (int) $bindings[1] - (int) $bindings[0] + 1;
            if ($size > $max) {
                $this->refused[] = $size;
                $pdo = new \PDOException('SQLSTATE[HY000]: General error: 3024 Query execution was interrupted, maximum statement execution time exceeded');
                $pdo->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];
                throw new QueryException('source', $sql, $bindings, $pdo);
            }
            $this->sizes[] = $size;
        });
    }

    public function test_the_page_id_scan_reads_in_smaller_windows_after_3024_and_still_finds_every_value(): void
    {
        $this->capAbove(20000);

        $ids = Specials::unmappedPageIds(new Context('likha'));

        $this->assertSame(range(7000, 7000 + count(self::IDS) - 1), array_map('intval', $ids));
        $this->assertNotEmpty($this->refused);
        $this->assertSame(1000000, max($this->refused), 'it starts at the old window');
        $this->assertGreaterThanOrEqual(Windows::FLOOR, min($this->sizes), 'never below the floor');
        $this->assertLessThanOrEqual(20000, max($this->sizes));
        // after 3 reads in a row the window is doubled again (and refused again here): more than one refusal at 31,250
        $this->assertGreaterThan(1, count(array_filter($this->refused, fn ($s) => $s === 31250)));
    }

    public function test_below_the_floor_the_read_stops_with_the_table_column_and_range(): void
    {
        $this->capAbove(3000);

        try {
            Specials::unmappedPageIds(new Context('likha'));
            $this->fail('expected the read to stop');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('chatbot_replies.page_id', $e->getMessage());
            $this->assertStringContainsString('ids 1..5000', $e->getMessage());
            $this->assertStringContainsString('3024', $e->getMessage());
        }
        $this->assertSame([], $this->sizes);
        $this->assertGreaterThanOrEqual(Windows::FLOOR, min($this->refused), 'never below the floor');
    }

    public function test_another_error_is_not_retried(): void
    {
        $n = 0;
        $this->src()->beforeExecuting(function (string $sql, array $bindings) use (&$n) {
            if (!str_contains($sql, 'chatbot_replies') || !str_contains($sql, 'between')) return;
            $n++;
            $pdo = new \PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded');
            $pdo->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
            throw new QueryException('source', $sql, $bindings, $pdo);
        });

        $this->expectException(QueryException::class);
        try {
            Specials::unmappedPageIds(new Context('likha'));
        } finally {
            $this->assertSame(1, $n);
        }
    }

    public function test_the_windows_follow_each_other_with_no_gap_and_cover_the_range(): void
    {
        $seen = [];
        $refuse = [[1, 50000], [75001, 50000]]; // a cold patch at the start, and another right after the window grew back
        Windows::walk('t', 'c', 1, 400000, 50000, function (int $a, int $b) use (&$seen, &$refuse) {
            if (in_array([$a, $b - $a + 1], $refuse, true)) {
                $refuse = array_values(array_filter($refuse, fn ($r) => $r !== [$a, $b - $a + 1]));
                $pdo = new \PDOException('3024');
                $pdo->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'];
                throw new QueryException('source', 'select', [$a, $b], $pdo);
            }
            $seen[] = [$a, $b];

            return null;
        });

        $this->assertSame(1, $seen[0][0]);
        foreach ($seen as $i => [$a, $b]) {
            if ($i > 0) $this->assertSame($seen[$i - 1][1] + 1, $a, 'no gap and no overlap');
            $this->assertLessThanOrEqual(50000, $b - $a + 1, 'never above the start');
        }
        $this->assertGreaterThanOrEqual(400000, end($seen)[1]);
        $this->assertSame([], $refuse);
    }

    public function test_halved_windows_double_after_3_successes(): void
    {
        $seen = [];
        $refusedOnce = false;
        Windows::walk('t', 'c', 1, 200000, 40000, function (int $a, int $b) use (&$seen, &$refusedOnce) {
            $size = $b - $a + 1;
            if (!$refusedOnce && $size === 40000) {
                $refusedOnce = true;
                $pdo = new \PDOException('3024');
                $pdo->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'];
                throw new QueryException('source', 'select', [$a, $b], $pdo);
            }
            $seen[] = $size;

            return null;
        });

        // refused at 40,000 -> 20,000 three times -> doubled to 40,000 (the start, never more)
        $this->assertSame([20000, 20000, 20000, 40000, 40000, 40000, 40000], $seen);
    }

    public function test_the_targets_highest_own_id_is_read_from_the_key_ends_without_an_or(): void
    {
        $ctx = new Context('likha');
        [$lo, $hi] = $ctx->range('chatbot_replies');
        $this->assertSame([self::OFFSET + 1, self::OFFSET + 2100000], [$lo, $hi]);
        $row = fn (int $id) => ['id' => $id, 'page_id' => 1, 'psid' => 1, 'status' => 'sent', 'sent_at' => now()];
        $t = $this->tgt()->table('chatbot_replies');
        $sql = [];
        $this->tgt()->listen(function ($q) use (&$sql) {
            if (str_contains($q->sql, 'max(')) $sql[] = $q->sql;
        });

        $this->assertSame(0, $ctx->ownMax('chatbot_replies'), 'no own rows');

        $t->insert([$row(5), $row(90)]);
        $t->insert($row($lo + 7)); // a moved row: never the target's own
        $this->assertSame(90, $ctx->ownMax('chatbot_replies'), 'only below the offset');

        $t->insert($row($hi + 3));
        $t->insert($row($hi + 40));
        $this->assertSame($hi + 40, $ctx->ownMax('chatbot_replies'), 'both: the one above top');

        $t->whereIn('id', [5, 90])->delete();
        $this->assertSame($hi + 40, $ctx->ownMax('chatbot_replies'), 'only above top');

        $this->assertNotEmpty($sql);
        foreach ($sql as $s) $this->assertStringNotContainsString(' or ', strtolower($s), 'one plain range per read: ' . $s);
    }

    public function test_the_plan_prints_a_progress_line_per_table_with_the_window(): void
    {
        $this->capAbove(20000);

        $out = $this->moveOutput(['--plan' => true]);

        $this->assertMatchesRegularExpression('/s\] chatbot_replies\.page_id: ids 1\.\.2100000 in \d+ reads, window now [\d,]+ \(start 1,000,000, smallest 15,625\)/', $out);
        $this->assertMatchesRegularExpression('/s\] botcake_chats\.page_id: /', $out);
    }
}
