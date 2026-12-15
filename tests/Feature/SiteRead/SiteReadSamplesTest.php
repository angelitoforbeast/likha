<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use App\Services\SiteRead\ReplyError;
use App\Services\SiteRead\ResultsRead;
use App\Services\SiteRead\SiteReadResponse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Spec 357: the sample answers in tests/Fixtures/site-reads/likha-samples, which the partner side runs its response
 * checker against. Each one is produced here by the real routes, guard and reads from made-up rows, and this test fails
 * when the code's answer and the committed file differ, so the samples can't drift from the code. To write them again
 * after a deliberate change: SITE_READ_WRITE_SAMPLES=1 vendor/bin/phpunit --filter SiteReadSamplesTest.
 *
 * Every file is the exact response body. index.json lists each file's request (method, path, query) and answer (status,
 * Content-Type, Cache-Control).
 */
class SiteReadSamplesTest extends SiteReadTestCase
{
    private const DIR = 'tests/Fixtures/site-reads/likha-samples';

    private array $index = [];
    private array $mismatches = [];

    private function keep(string $name, string $method, string $route, string $query, TestResponse $r): void
    {
        $file = $name . '.json';
        $this->index[] = ['file' => $file, 'request' => ['method' => $method, 'path' => '/api/gateway/site/reads/' . $route, 'query' => $query],
            'status' => $r->getStatusCode(), 'content_type' => $r->headers->get('Content-Type'), 'cache_control' => $r->headers->get('Cache-Control')];
        $this->compareOrWrite($file, (string) $r->getContent());
    }

    private function compareOrWrite(string $file, string $body): void
    {
        $path = base_path(self::DIR . '/' . $file);
        if (getenv('SITE_READ_WRITE_SAMPLES') === '1') {
            if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
            file_put_contents($path, $body);

            return;
        }
        if (!is_file($path) || file_get_contents($path) !== $body) $this->mismatches[] = $file;
    }

    private function seedRepliesDay(): void
    {
        $this->page('Page Uno', '1001');
        $day = '2026-12-04 ';
        $text = fn (string ...$t) => json_encode(array_map(fn ($s) => ['type' => 'text', 'text' => $s], $t));
        $rows = [
            ['kind' => 'send', 'status' => 'sent', 'via' => 'botcake', 'error' => null,
                'content' => json_encode([['type' => 'text', 'text' => 'Hello po! Order link: https://shop.example/o?u=24680135791113'], ['type' => 'image', 'url' => 'https://img.example/a.jpg'], ['type' => 'cards']])],
            ['kind' => 'manual', 'status' => 'sent', 'via' => 'forbeast', 'error' => null, 'content' => $text('Salamat po, ID 2468 0135 7911 13 is noted.')],
            ['kind' => 'sheet', 'status' => 'sent', 'via' => null, 'error' => null, 'content' => json_encode(['row' => ['A' => 'x']])],
            ['kind' => 'webhook', 'status' => 'failed', 'via' => null, 'error' => 'Error: something unexpected', 'content' => $text('not shown for this kind')],
            ['kind' => 'send', 'status' => 'partial', 'via' => 'forbeast', 'error' => 'Forbeast sent 1 of 2: "held: page_restricted"', 'content' => $text('Part one', 'Part two')],
            ['kind' => 'send', 'status' => 'skipped', 'via' => 'botcake', 'error' => 'Replies are switched off', 'content' => $text('Good morning')],
            ['kind' => 'send', 'status' => 'skipped', 'via' => 'botcake', 'error' => 'The page has no Botcake token.', 'content' => $text('Kumusta?')],
            ['kind' => 'send', 'status' => 'failed', 'via' => 'forbeast', 'error' => 'Forbeast is not set up (GATEWAY_URL is empty, or no Forbeast token and no GATEWAY_KEY).', 'content' => $text('Reminder')],
            ['kind' => 'send', 'status' => 'failed', 'via' => 'incepxionbot', 'error' => 'This page is not connected to the incepxion Meta app on the gateway (HTTP 409)', 'content' => $text('Follow up')],
            ['kind' => 'send', 'status' => 'skipped', 'via' => 'botcake', 'error' => "Customer can't be reached (#551) since 2026-12-01 08:00", 'content' => $text('Last call')],
            ['kind' => 'send', 'status' => 'failed', 'via' => 'forbeast', 'error' => 'Gateway did not answer (HTTP 0)', 'content' => $text('Your order is on the way')],
            ['kind' => 'send', 'status' => 'failed', 'via' => 'forbeast', 'error' => 'Gateway said "(#100) Invalid parameter" (HTTP 400)', 'content' => $text('Tracking: ABC123')],
            ['kind' => 'send', 'status' => 'failed', 'via' => 'botcake', 'error' => 'Botcake said "(#551) This person isn\'t available right now." (HTTP 400)', 'content' => $text('Hi ulit')],
            ['kind' => 'sheet', 'status' => 'failed', 'via' => null, 'error' => 'Google refused the row: The caller does not have permission', 'content' => null],
            ['kind' => 'send', 'status' => 'sent', 'via' => 'incepxionbot', 'error' => null, 'page_id' => 1002, 'content' => $text(str_repeat('Mahabang mensahe. ', 80))],
        ];
        foreach ($rows as $i => $row) {
            $this->reply(['sent_at' => $day . sprintf('08:%02d:00', $i)] + $row);
        }
    }

    public function test_357_samples_from_the_running_code_match_the_committed_files(): void
    {
        $this->onSite('likha');

        // Replies: one row of each kind, status and error_reason.
        $this->seedRepliesDay();
        $r = $this->read('replies', 'date=2026-12-04');
        $rows = $this->okData($r)['rows'];
        $this->assertSame(ReplyError::REASONS, array_values(array_intersect(ReplyError::REASONS, array_column($rows, 'error_reason'))), 'every error_reason');
        $this->assertEqualsCanonicalizing(['send', 'manual', 'sheet', 'other'], array_values(array_unique(array_column($rows, 'kind'))));
        $this->assertEqualsCanonicalizing(['sent', 'failed', 'skipped', 'partial'], array_values(array_unique(array_column($rows, 'status'))));
        $this->assertContains(true, array_column($rows, 'text_cut'));
        $this->keep('replies-every-kind-status-and-error', 'GET', 'replies', 'date=2026-12-04', $r);

        // A day of 101 rows: a first page with next, then the last page with next null.
        for ($i = 0; $i < 101; $i++) {
            $this->reply(['sent_at' => '2026-12-03 ' . sprintf('09:%02d:%02d', intdiv($i, 60), $i % 60), 'content' => json_encode([['type' => 'text', 'text' => 'row ' . $i]])]);
        }
        $r = $this->read('replies', 'date=2026-12-03&status=sent');
        $next = $this->okData($r)['next'];
        $this->assertIsString($next);
        $this->keep('replies-page-with-next', 'GET', 'replies', 'date=2026-12-03&status=sent', $r);
        $q = 'date=2026-12-03&status=sent&cursor=' . rawurlencode($next);
        $r = $this->read('replies', $q);
        $this->assertNull($this->okData($r)['next']);
        $this->keep('replies-last-page', 'GET', 'replies', $q, $r);

        $r = $this->read('replies', 'date=2026-12-01');
        $this->assertSame(['rows' => [], 'next' => null], $this->okData($r));
        $this->keep('replies-empty-day', 'GET', 'replies', 'date=2026-12-01', $r);

        // Results: the stored copy (200), then a missing copy queued (202 building) and one with no room (202 try_later).
        $copy = SiteReadFieldsTest::markedCopy();
        $copy['out']['by_via']['incepxionbot'] = $copy['out']['funnel'];
        Cache::put('chatbot-results:copy:v3:' . ChatbotResults::requestId([]), $copy, 3600);
        $r = $this->read('results');
        $this->okData($r);
        $this->keep('results-200', 'GET', 'results', '', $r);
        $r = $this->read('results', 'from=2026-11-01&to=2026-11-30');
        $this->assertSame(['status' => 'building'], $this->okData($r, 202));
        $this->keep('results-202-building', 'GET', 'results', 'from=2026-11-01&to=2026-11-30', $r);
        for ($i = 0; $i < ResultsRead::NEW_SETS_PER_HOUR; $i++) Cache::add('site-read:results:new:' . $i, 1, 3600);
        $r = $this->read('results', 'from=2026-10-01&to=2026-10-31');
        $this->assertSame(['status' => 'try_later'], $this->okData($r, 202));
        $this->keep('results-202-try-later', 'GET', 'results', 'from=2026-10-01&to=2026-10-31', $r);

        // Nav: links with a section and without one, then a site whose links have no sections at all.
        DB::table('nav_link_role_visibility')->delete();
        DB::table('nav_links')->delete();
        $link = fn (string $key, string $label, string $url, int $order, ?string $section) => DB::table('nav_links')->insert(['key' => $key, 'label' => $label,
            'route_url' => $url, 'icon' => 'fa-solid fa-circle', 'active_pattern' => ltrim($url, '/') . '*', 'sort_order' => $order, 'is_active' => true,
            'section' => $section, 'created_at' => now(), 'updated_at' => now()]);
        $link('orders', 'Order Summary', '/encoder/summary', 1, null);
        $link('replies', 'Replies', '/chatbot/replies', 2, 'Chat');
        $link('results', 'Results', '/chatbot/results', 3, 'Chat');
        $link('daily', 'Daily Output', '/ads_manager/daily-output', 4, 'Ads');
        $r = $this->read('nav');
        $this->okData($r);
        $this->keep('nav-with-sections', 'GET', 'nav', '', $r);
        DB::table('nav_links')->update(['section' => null]);
        $r = $this->read('nav');
        $this->assertSame([null], array_values(array_unique(array_column($this->okData($r)['links'], 'section'))));
        $this->keep('nav-without-sections', 'GET', 'nav', '', $r);

        // One of each error envelope, each from a real request.
        $this->keep('error-401-refused', 'GET', 'nav', '', $this->assertCode($this->read('nav', '', ['signature' => 'v1=' . str_repeat('0', 64)]), 'refused'));
        $this->keep('error-403-actor', 'GET', 'nav', '', $this->assertCode($this->read('nav', '', ['actor' => '43']), 'actor'));
        $this->keep('error-405-method', 'POST', 'nav', '', $this->assertCode($this->read('nav', '', ['send_method' => 'POST', 'method' => 'POST']), 'method'));
        $json = '{"date":"2026-12-04"}';
        $this->keep('error-413-body', 'GET', 'replies', 'date=2026-12-04', $this->assertCode($this->read('replies', 'date=2026-12-04',
            ['content' => $json, 'body' => $json, 'server' => ['CONTENT_LENGTH' => (string) strlen($json), 'CONTENT_TYPE' => 'application/json']]), 'body'));
        $this->keep('error-422-filters', 'GET', 'replies', 'date=2026-12-06', $this->assertCode($this->read('replies', 'date=2026-12-06'), 'filters'));

        $armed = 1;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed) {
            if ($armed === 1 && str_contains($sql, 'from "chatbot_replies"')) {
                $armed = 0;
                $pdo = new \PDOException('Query execution was interrupted');
                $pdo->errorInfo = ['HY000', 3024, 'Query execution was interrupted'];
                throw new QueryException('sqlite', $sql, [], $pdo);
            }
        });
        $this->keep('error-503-too-slow', 'GET', 'replies', 'date=2026-12-04', $this->assertCode($this->read('replies', 'date=2026-12-04'), 'too_slow'));
        for ($i = 0; $i < 201; $i++) DB::table('nav_links')->insert(['key' => 'x' . $i, 'label' => 'L' . $i, 'route_url' => '/p' . $i, 'sort_order' => 10 + $i,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->keep('error-503-unavailable', 'GET', 'nav', '', $this->assertCode($this->read('nav'), 'unavailable'));
        $this->app->instance(ResultsRead::class, new class extends ResultsRead {
            public function __construct()
            {
            }

            public function read(array $in): array
            {
                return [200, ['funnel' => ['x' => str_repeat('a', SiteReadResponse::MAX_BYTES)]]];
            }
        });
        $this->keep('error-503-too-large', 'GET', 'results', '', $this->assertCode($this->read('results'), 'too_large'));

        // Spec 368d B7: a read that names a company not active on this site (here: no such company).
        $this->keep('error-404-company', 'GET', 'nav', 'company=nobody', $this->assertCode($this->read('nav', 'company=nobody'), 'company'));
        // Spec 393: a page read whose key is not in config/site_page_reads.php.
        // (Spec 394 kept the same sample; spec 398 keeps one.)
        $this->keep('error-404-not-found', 'GET', 'page/no-such-page', 'site_user=1', $this->assertCode($this->read('page/no-such-page', 'site_user=1'), 'not_found'));

        $this->actors(null);
        $this->keep('error-404-not-enabled', 'GET', 'nav', '', $this->assertCode($this->read('nav'), 'not_enabled'));
        $this->actors('forbeast:42');
        $this->travel(61)->seconds();
        for ($i = 0; $i < 60; $i++) $this->send('GET', '/api/gateway/site/reads/nav');
        $this->keep('error-429-slow-down', 'GET', 'nav', '', $this->assertCode($this->read('nav'), 'slow_down'));

        // Spec 397: a page export with no rows (a CEO, who reads every page; the export itself is stubbed to find none).
        $this->travel(61)->seconds();
        $this->actors('forbeast:42');
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2025_07_08_154202_create_employee_profiles_table.php',
            'database/migrations/2025_07_08_160206_rename_position_to_role_in_employee_profiles_table.php',
            'database/migrations/2025_07_11_104025_add_supervisor_id_to_employee_profiles_table.php',
        ]]);
        $this->app->bind(\App\Services\SiteReads\Pages\Shipping\HoldDownloadExport::class, fn () => new class extends \App\Services\SiteReads\Pages\Shipping\HoldDownloadExport {
            public function export(array $params, \App\Models\User $siteUser): ?array
            {
                return null;
            }
        });
        $ceo = \App\Models\User::create(['name' => 'Sample CEO', 'email' => 'sample-ceo@example.test', 'password' => 'secret-password']);
        $ceo->employeeProfile()->update(['role' => 'CEO', 'status' => 'Active']);
        $q = 'site_user=' . $ceo->id;
        $this->keep('error-409-empty', 'GET', 'export/hold-download', $q, $this->assertCode($this->read('export/hold-download', $q), 'empty'));

        $this->assertSame(array_keys(SiteReadResponse::STATUS), array_values(array_intersect(array_keys(SiteReadResponse::STATUS),
            array_map(fn ($e) => json_decode((string) file_get_contents(base_path(self::DIR . '/' . $e['file'])), true)['error'] ?? null, $this->index))), 'every error code');
        $this->compareOrWrite('index.json', json_encode($this->index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->assertSame([], $this->mismatches, 'the code answers differently from these committed samples; write them again only after a deliberate change');
    }

    private function assertCode(TestResponse $r, string $code): TestResponse
    {
        $this->assertError($r, SiteReadResponse::STATUS[$code], $code);

        return $r;
    }
}
