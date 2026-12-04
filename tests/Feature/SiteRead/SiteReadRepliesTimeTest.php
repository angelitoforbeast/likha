<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\ReplyRows;
use App\Services\SiteRead\ResultsRead;
use App\Services\SiteRead\SiteReadResponse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 354, cases 354.7 and 354.14 (size): a Replies statement stopped at its limit answers 503 too_slow with no rows
 * and leaves the next query alone; the statement carries its own limit on MySQL and MariaDB; a full 100-row page with
 * the longest values and worst escaping stays under 1 MiB; anything over 1 MiB is refused whole. The real MySQL timing
 * is in the result (local throwaway server).
 */
class SiteReadRepliesTimeTest extends SiteReadTestCase
{
    #[DataProvider('sites')]
    public function test_354_7_a_statement_stopped_at_its_limit_answers_too_slow_with_no_rows(string $site): void
    {
        $this->onSite($site);
        for ($i = 0; $i < 3; $i++) $this->reply();
        foreach ([3024, 1317, 1969] as $code) {
            $armed = true;
            DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $code) {
                if ($armed && str_contains($sql, 'from "chatbot_replies"')) {
                    $armed = false;
                    $pdo = new \PDOException('Query execution was interrupted');
                    $pdo->errorInfo = ['HY000', $code, 'Query execution was interrupted'];
                    throw new QueryException('sqlite', $sql, [], $pdo);
                }
            });
            $r = $this->read('replies', 'date=2026-12-05');
            $this->assertError($r, 503, 'too_slow');
            // The next query runs as usual.
            $this->assertCount(3, $this->okData($this->read('replies', 'date=2026-12-05'))['rows']);
        }
        // Any other database error: 503 unavailable, nothing from the exception.
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'from "chatbot_replies"')) throw new QueryException('sqlite', $sql, ['BINDING-MARKER'], new \PDOException('SECRET-SQL-MARKER'));
        });
        $r = $this->read('replies', 'date=2026-12-05');
        $this->assertError($r, 503, 'unavailable');
        $this->assertStringNotContainsString('MARKER', $r->getContent());
    }

    public function test_354_7_the_limit_is_on_the_statement_only(): void
    {
        $sql = 'select "id" from "chatbot_replies" where "sent_at" >= ? order by "id" desc limit 101';
        // Driver per connection: sqlite here has none.
        $this->assertSame($sql, ReplyRows::limited($sql));
        config(['database.connections.fake_mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'x']]);
        $mysql = new class(new \PDO('sqlite::memory:'), 'x', '', ['driver' => 'mysql']) extends \Illuminate\Database\MySqlConnection {
            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                return (object) ['v' => '8.0.42'];
            }
        };
        DB::swap(new class($mysql) {
            public function __construct(private $c)
            {
            }

            public function connection($name = null)
            {
                return $this->c;
            }

            public function __call($m, $a)
            {
                return $this->c->$m(...$a);
            }
        });
        $this->assertSame('select /*+ MAX_EXECUTION_TIME(3000) */ "id" from "chatbot_replies" where "sent_at" >= ? order by "id" desc limit 101', ReplyRows::limited($sql));
        $this->assertStringNotContainsString('SET SESSION', ReplyRows::limited($sql));
    }

    #[DataProvider('sites')]
    public function test_354_14_a_full_page_with_the_longest_values_stays_under_one_mib(string $site): void
    {
        $this->onSite($site);
        // The longest page name (255 characters that JSON escapes to 6 bytes each).
        $this->page(str_repeat("\u{2028}", 255), '1001');
        $text = str_repeat("\u{2029}", 5000);
        for ($i = 0; $i < 101; $i++) {
            $this->reply(['content' => json_encode([['type' => 'text', 'text' => $text]]), 'status' => 'skipped', 'via' => 'forbeast', 'route' => str_repeat('a', 30),
                'error' => 'Botcake said "' . str_repeat('"', 150) . ' (#12345)" (HTTP 599)']);
        }
        config(['services.gateway.urls' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaa=https://x.test']);
        $r = $this->read('replies', 'date=2026-12-05');
        $bytes = strlen($r->getContent());
        $rows = $this->okData($r)['rows'];
        $this->assertCount(100, $rows);
        $this->assertSame(1000, mb_strlen($rows[0]['text']));
        $this->assertLessThan(850000 + 1000, $bytes);
        $this->assertLessThan(SiteReadResponse::MAX_BYTES, $bytes);
        fwrite(STDOUT, "\n[354.14] worst-case 100-row page: $bytes bytes\n");
    }

    #[DataProvider('sites')]
    public function test_354_7_a_response_over_one_mib_is_refused_whole(string $site): void
    {
        $this->onSite($site);
        $big = new class extends ResultsRead {
            public function __construct()
            {
            }

            public function read(array $in): array
            {
                return [200, ['funnel' => ['x' => str_repeat('a', SiteReadResponse::MAX_BYTES)]]];
            }
        };
        $this->app->instance(ResultsRead::class, $big);
        $r = $this->read('results');
        $this->assertError($r, 503, 'too_large');
        $this->assertLessThan(100, strlen($r->getContent()));
        // Exactly at the limit passes; one byte over fails.
        $base = strlen(json_encode(['v' => 1, 'site' => $site, 'generated_at' => '2026-12-05T10:00:00+08:00', 'data' => ['s' => '']], SiteReadResponse::FLAGS));
        $this->assertSame(200, SiteReadResponse::ok($site, ['s' => str_repeat('a', SiteReadResponse::MAX_BYTES - $base)])->getStatusCode());
        $this->assertSame(503, SiteReadResponse::ok($site, ['s' => str_repeat('a', SiteReadResponse::MAX_BYTES - $base + 1)])->getStatusCode());
    }
}
