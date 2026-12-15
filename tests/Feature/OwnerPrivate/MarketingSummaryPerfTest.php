<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\SitePageReadController;
use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Item\ReturnedQueryPerfTest;
use Tests\Feature\SiteRead\SiteReadTestCase;
use Tests\TestCase;

/**
 * Spec 395 S-395.3: each Marketing Summary key timed on MySQL with made-up data sized like live (perf-395-seed.sql:
 * 100 pages, 120 days to 2026-12-15, 1.56 M orders, 0.98 M J&T rows, 72,000 ad rows, 12,000 primary rows, 60,000
 * edit-log rows). NOT part of the normal suite: skipped unless PERF_395=1 and every PERF_DB_* names a throwaway MySQL
 * already seeded with that file (same rules as ReturnedQueryPerfTest: no defaults, never the app's own database).
 *
 * Every read goes through the signed API (GET /api/gateway/site/reads/page/{key}) as the CEO, so the time includes the
 * guard, the checks and the key's time limit and row cap. Each key: one cold run (an empty cache), then
 * PERF_395_RUNS (default 3) warm runs. PERF_395_OUT: a file for the JSON results.
 */
class MarketingSummaryPerfTest extends TestCase
{
    private const ENV = ['PERF_DB_HOST', 'PERF_DB_PORT', 'PERF_DB_USER', 'PERF_DB_PASSWORD', 'PERF_DB_DATABASE'];

    private const SECRET = 'perf-root-secret';

    private const HOST = 'https://likhaaitech.com';

    private const CEO = 900001;

    private const RANGES = [
        '1 day' => ['2026-12-15', '2026-12-15'],
        '7 days' => ['2026-12-09', '2026-12-15'],
        '14 days' => ['2026-12-02', '2026-12-15'],
        '31 days' => ['2026-11-15', '2026-12-15'],
        '92 days' => ['2026-09-15', '2026-12-15'],
    ];

    private int $nonce = 0;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PERF_395') !== '1') {
            $this->markTestSkipped('perf only: set PERF_395=1 and every PERF_DB_*');
        }
        $target = ReturnedQueryPerfTest::perfTarget(array_combine(self::ENV, array_map('getenv', self::ENV)), (array) config('database.connections'));
        if (is_string($target)) {
            $this->fail("Refusing the perf run: $target.");
        }
        config(['database.connections.perf' => $target + [
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null,
        ]]);
        DB::setDefaultConnection('perf');
        DB::connection('perf')->disableQueryLog();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        config([
            'app.url' => self::HOST, 'cache.default' => 'array', 'cache.stores.perf_limiter' => ['driver' => 'array'], 'cache.limiter' => 'perf_limiter',
            'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_perf', 'services.forbeast_site.secret' => self::SECRET,
        ]);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        Cache::clearResolvedInstances();
        \Illuminate\Support\Facades\RateLimiter::clearResolvedInstances();
        $this->travelTo(Carbon::parse('2026-12-16 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        SitePageReadController::$clock = null;
        parent::tearDown();
    }

    /** @return array{0: int, 1: float, 2: int, 3: array<string, mixed>} status, ms, answer bytes, the decoded answer */
    private function timed(string $key, array $query): array
    {
        $query['site_user'] = (string) self::CEO;
        $raw = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $path = '/api/gateway/site/reads/page/' . $key;
        $ts = (string) now()->getTimestamp();
        $nonce = md5('perf' . (++$this->nonce) . microtime());
        $request = Request::create(self::HOST . $path . '?' . $raw, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        foreach (['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => '42',
            'X-Site-Read-Signature' => 'v1=' . SiteReadTestCase::signature(self::SECRET, $path, $raw, $ts, $nonce, '42')] as $n => $v) {
            $request->headers->set($n, $v);
        }
        $kernel = $this->app->make(HttpKernel::class);
        $t = microtime(true);
        $response = $kernel->handle($request);
        $ms = (microtime(true) - $t) * 1000;
        $kernel->terminate($request, $response);
        Auth::forgetGuards();
        // The rate limits are per minute: a perf run makes more reads than a person.
        Cache::store('perf_limiter')->flush();

        return [$response->getStatusCode(), round($ms), strlen((string) $response->getContent()), json_decode((string) $response->getContent(), true) ?? []];
    }

    public function test_S_395_3_every_key_on_live_sized_data(): void
    {
        $this->assertNotNull(User::find(self::CEO), 'perf-395-seed.sql was not run');
        $runs = max(1, (int) (getenv('PERF_395_RUNS') ?: 3));
        $out = [];
        $line = function (string $key, string $range, string $kind, array $r) use (&$out) {
            [$status, $ms, $bytes, $json] = $r;
            $meta = $json['data']['meta'] ?? null;
            $row = ['key' => $key, 'range' => $range, 'run' => $kind, 'status' => $status, 'ms' => $ms, 'bytes' => $bytes,
                'rows' => $meta['rows'] ?? null, 'capped' => $meta['capped'] ?? null, 'error' => $json['error'] ?? null,
                'ready' => $json['data']['data']['ready'] ?? null, 'total' => $json['data']['data']['total'] ?? null];
            $out[] = $row;
            fwrite(STDERR, json_encode($row) . "\n");
        };

        $line('marketing-summary-columns', '-', 'cold', $this->timed('marketing-summary-columns', []));
        for ($i = 1; $i <= $runs; $i++) $line('marketing-summary-columns', '-', "warm $i", $this->timed('marketing-summary-columns', []));
        foreach (['-' => [], 'page' => ['page' => 'Perf Page 07'], 'rts since Dec 1' => ['scope' => 'rts', 'from_date' => '2026-12-01'], 'page 500' => ['p' => '500']] as $name => $q) {
            for ($i = 1; $i <= $runs; $i++) $line('marketing-summary-edit-logs', $name, "run $i", $this->timed('marketing-summary-edit-logs', $q));
        }

        foreach (self::RANGES as $range => [$from, $to]) {
            $q = ['start_date' => $from, 'end_date' => $to];
            // The table: cold (the page computes days for owner_private.inline_seconds, then answers 202), the warm job,
            // then warm reads.
            Cache::flush();
            $line('marketing-summary', $range, 'cold', $this->timed('marketing-summary', $q));
            $t = microtime(true);
            Artisan::call('owner-private:warm', ['--seconds' => 900]);
            $out[] = ['key' => 'owner-private:warm', 'range' => $range, 'run' => 'job', 'ms' => round((microtime(true) - $t) * 1000)];
            fwrite(STDERR, json_encode(end($out)) . "\n");
            for ($i = 1; $i <= $runs; $i++) $line('marketing-summary', $range, "warm $i", $this->timed('marketing-summary', $q));

            foreach (['marketing-summary-page' => $q + ['page_key' => 'perf page 07'], 'marketing-summary-breakdown' => $q,
                'marketing-summary-daily' => $q] as $key => $kq) {
                for ($i = 1; $i <= $runs; $i++) $line($key, $range, "run $i", $this->timed($key, $kq));
            }
        }

        if ($file = getenv('PERF_395_OUT')) file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT));
        $this->assertNotEmpty($out);
    }

    /**
     * On MySQL (where sqlite can't run daily/data's temporary tables): the Daily key's data is the page's own answer for
     * the same CEO and range, and so are the page breakdown's and the item summary's.
     */
    public function test_S_395_1_on_mysql_the_keys_answer_as_the_page(): void
    {
        $ceo = User::find(self::CEO);
        $this->assertNotNull($ceo, 'perf-395-seed.sql was not run');
        $q = ['start_date' => '2026-12-09', 'end_date' => '2026-12-15'];
        Artisan::call('owner-private:warm', ['--seconds' => 900]);
        foreach ([['marketing-summary-daily', '/owner/private/daily/data', $q, $q],
            ['marketing-summary-page', '/owner/private/page-range-breakdown', $q + ['page_key' => 'perf page 07'], $q + ['page_key' => 'perf page 07']],
        ] as [$key, $path, $keyQ, $webQ]) {
            $web = $this->actingAs($ceo)->getJson($path . '?' . http_build_query($webQ));
            Auth::forgetGuards();
            $this->assertSame(200, $web->getStatusCode(), $key);
            [$status, , , $json] = $this->timed($key, $keyQ);
            $this->assertSame(200, $status, $key);
            $this->assertSame(json_encode($web->json()), json_encode($json['data']['data']), $key);
            fwrite(STDERR, "$key: same as $path (" . strlen((string) $web->getContent()) . " bytes)\n");
        }
    }
}
