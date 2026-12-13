<?php

namespace Tests\Feature\MetaAds;

use App\Services\MetaAds\Graph;
use App\Services\MetaAds\GraphException;
use App\Services\MetaAds\Sync;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 374: Meta's app limit (Graph error 4) on Incepxion after five "Sync now" in a day. Graph records Meta's usage
 * headers and its errors, does not ask again on an app-level limit, pauses the app's calls at 90% app usage, and
 * "Sync now" waits while a sync runs and for 15 minutes after one ended. Fake Graph HTTP only.
 */
class MetaAppLimitTest extends MetaAdsTestCase
{
    private const DATE = '2026-12-13';

    /** @var list<array> the answers the fake gives, in turn (the last one repeats): [json, status, headers] */
    private array $answers = [];
    private bool $faked = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:34:10', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Every Graph request gets the next of $answers; each call is counted in $graphCalls (path only). */
    private function fakeAnswers(array ...$answers): void
    {
        $this->answers = $answers;
        if ($this->faked) return; // every Http::fake callback is called on each request: one is enough
        $this->faked = true;
        Http::fake(function (Request $req) {
            $this->graphCalls[] = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

            return Http::response($a[0], $a[1] ?? 200, $a[2] ?? []);
        });
    }

    private static function usage(int $app, ?float $account = null, ?int $business = null): array
    {
        $h = ['x-app-usage' => json_encode(['call_count' => $app, 'total_cputime' => (int) ($app / 2), 'total_time' => (int) ($app / 3)])];
        if ($account !== null) $h['x-ad-account-usage'] = json_encode(['acc_id_util_pct' => $account, 'reset_time_duration' => 0]);
        if ($business !== null) {
            $h['x-business-use-case-usage'] = json_encode(['123' => [
                ['type' => 'ads_insights', 'call_count' => 3, 'total_cputime' => $business, 'total_time' => 1, 'estimated_time_to_regain_access' => 0],
                ['type' => 'ads_management', 'call_count' => 1, 'total_cputime' => 1, 'total_time' => 1, 'estimated_time_to_regain_access' => 0],
            ]]);
        }

        return $h;
    }

    private static function error(int $code, string $message, ?int $subcode = null): array
    {
        return ['error' => array_filter(['message' => $message, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $subcode], fn ($v) => $v !== null)];
    }

    private function graph(): Graph
    {
        return app(Graph::class);
    }

    // ---- Item 1: usage and errors are recorded ----

    public function test_374_1_the_highest_usage_per_header_per_minute_is_kept_in_the_cache(): void
    {
        $this->fakeAnswers(
            [['data' => []], 200, self::usage(41, 12.5, 7)],
            [['data' => []], 200, self::usage(28, 30.25)],
            [['data' => []], 200, self::usage(9)],
        );

        $written = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\KeyWritten::class, function ($e) use (&$written) { $written[] = $e->key; });
        $m34 = self::DATE . ' 13:34';

        $this->graph()->get('act_111/ads', [], self::TOKEN_ANA);
        $this->graph()->get('act_111/ads', [], self::TOKEN_ANA);
        $this->assertSame([
            'app'        => ['latest' => 28.0, 'max' => 41.0, 'minute' => $m34],
            'business'   => ['latest' => 7.0, 'max' => 7.0, 'minute' => $m34],
            'ad_account' => ['latest' => 30.25, 'max' => 30.25, 'minute' => $m34],
        ], Graph::usage(), 'per header: the latest %, and the highest % of the minute');

        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:35:05', 'Asia/Manila'));
        $this->graph()->get('act_111/ads', [], self::TOKEN_ANA);
        $this->assertSame(['latest' => 9.0, 'max' => 9.0, 'minute' => self::DATE . ' 13:35'], Graph::usage()['app'], 'the max is reset when the minute changes');
        $this->assertSame(['minute' => self::DATE . ' 13:35', 'app' => 9.0, 'business' => 7.0, 'ad_account' => 30.25],
            array_diff_key(Graph::status()['usage'], ['at' => 1]));

        $this->assertSame(array_fill(0, 3, Graph::STATE_KEY . '999000'), $written, 'one fixed key, one write per answer: no key per minute');
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', '%usage%')->count(), 'kept in the cache, not the database');
    }

    public function test_374_1_a_graph_error_writes_one_compact_line_without_token_or_proof(): void
    {
        $this->connect($ana = $this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $c = app(\App\Services\MetaAds\Connections::class)->get($ana->id);
        $token = app(\App\Services\MetaAds\Connections::class)->token($c);
        $this->fakeAnswers([self::error(100, 'Invalid parameter', 1487390), 400]);
        Log::spy();

        try {
            $this->graph()->get('https://graph.facebook.com/v25.0/act_111/insights?access_token=EAAB-in-next-url&after=p2', [], $token);
            $this->fail('the error is thrown');
        } catch (GraphException $e) {
            $this->assertSame(100, $e->graphCode);
        }

        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => $m === '[MetaGraph] error code=100 subcode=1487390 path=/act_111/insights connection=' . $c['ref']);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains($m, 'EAAB') || str_contains($m, 'appsecret') || str_contains($m, 'after='))]);
        $this->assertSame(['code' => 100, 'subcode' => 1487390, 'path' => '/act_111/insights', 'connection' => $c['ref']],
            array_diff_key(Graph::status()['error'], ['at' => 1]));
        $this->assertStringNotContainsString('EAAB', json_encode(Cache::get(Graph::STATE_KEY . '999000')));
    }

    public function test_374_1_the_ad_accounts_page_shows_the_usage_and_the_last_error_in_one_line(): void
    {
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fakeAnswers([self::error(4, 'Application request limit reached'), 400, self::usage(100, 22.5)]);
        $this->actingAs($this->user('CEO', 'ceo@example.test'));

        $html = $this->get('/ads_manager/meta/ad-accounts')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="meta-usage-line">\s*Meta usage: app 100%, ad account 22.5% \(Dec 13, 2026 1:34 PM\)\.\s*'
            . 'Last Meta error: code 4 at Dec 13, 2026 1:34 PM\.\s*</p>#', $html);
        $this->assertStringContainsString('Application request limit reached', $html, 'the existing failed-read box is still there');
    }

    // ---- Item 2: back off instead of asking again ----

    public static function appLimits(): array
    {
        return ['4 app' => [4], '17 user' => [17], '613 calls per hour' => [613]];
    }

    #[DataProvider('appLimits')]
    public function test_374_2_an_app_level_limit_is_thrown_at_once_without_waiting(int $code): void
    {
        $this->fakeAnswers([self::error($code, 'Application request limit reached'), 400]);

        try {
            $this->graph()->get('act_111/insights', [], self::TOKEN_ANA);
            $this->fail('the limit is thrown');
        } catch (GraphException $e) {
            $this->assertTrue($e->rateLimited(), 'callers keep their rate-limit handling');
        }

        $this->assertCount(1, $this->graphCalls, 'asked once');
        Sleep::assertNeverSlept();

        // Unchanged: an ad-account limit (80004) still waits and asks again, and a transient error is retried on a retrying() copy.
        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:40', 'Asia/Manila')); // after the 5-minute pause the limit started
        $this->graphCalls = [];
        $this->fakeAnswers([self::error(80004, 'too many calls to this ad account'), 400], [['data' => []]]);
        $this->assertSame(['data' => []], $this->graph()->get('act_111/insights', [], self::TOKEN_ANA));
        $this->fakeAnswers([self::error(2, 'Service temporarily unavailable'), 500], [['data' => []]]);
        $this->assertSame(['data' => []], $this->graph()->retrying()->get('act_111/insights', [], self::TOKEN_ANA));
        $this->assertCount(4, $this->graphCalls, json_encode($this->graphCalls));
    }

    public function test_374_2_app_usage_at_90_percent_pauses_the_apps_calls_for_5_minutes(): void
    {
        $this->fakeAnswers([['data' => [['id' => 'a1']]], 200, self::usage(91)], [['data' => []], 200, self::usage(20)]);

        $this->assertSame(['data' => [['id' => 'a1']]], $this->graph()->get('act_111/ads', [], self::TOKEN_ANA), 'the answer that reported 91% is used');

        foreach ([self::TOKEN_ANA, self::TOKEN_BEN] as $token) {
            try {
                $this->graph()->get('act_111/insights', [], $token);
                $this->fail('refused while paused');
            } catch (GraphException $e) {
                $this->assertTrue($e->rateLimited(), 'the same class and code as a rate limit');
                $this->assertSame(4, $e->graphCode);
                $this->assertStringContainsString('calls paused until 1:39 PM', $e->getMessage());
            }
        }
        $this->assertCount(1, $this->graphCalls, 'no call while paused, whatever the token');

        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:39:11', 'Asia/Manila'));
        $this->assertSame(['data' => []], $this->graph()->get('act_111/insights', [], self::TOKEN_ANA));
        $this->assertCount(2, $this->graphCalls);
    }

    public function test_374_2_error_4_without_a_usage_header_pauses_the_app_for_5_minutes(): void
    {
        // No usage header at all: the app-wide limit (4) alone starts the pause.
        $this->fakeAnswers([self::error(4, 'Application request limit reached'), 400], [['data' => []]]);

        try {
            $this->graph()->get('act_111/insights', [], self::TOKEN_ANA);
            $this->fail('the limit is thrown');
        } catch (GraphException $e) {
            $this->assertSame(4, $e->graphCode);
        }

        // Another token of the same app is refused without a call: the pause is per app.
        try {
            $this->graph()->get('act_222/insights', [], self::TOKEN_BEN);
            $this->fail('refused while paused');
        } catch (GraphException $e) {
            $this->assertTrue($e->rateLimited());
            $this->assertStringContainsString('calls paused until 1:39 PM', $e->getMessage());
        }
        $this->assertCount(1, $this->graphCalls);

        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:39:11', 'Asia/Manila'));
        $this->assertSame(['data' => []], $this->graph()->get('act_222/insights', [], self::TOKEN_BEN));
        $this->assertCount(2, $this->graphCalls);
    }

    public static function notAppWide(): array
    {
        return ['17 one user' => [17], '613 calls per hour' => [613]];
    }

    #[DataProvider('notAppWide')]
    public function test_374_2_a_user_or_account_limit_is_not_retried_and_does_not_pause_the_app(int $code): void
    {
        $this->fakeAnswers([self::error($code, 'User request limit reached'), 400], [['data' => []]]);

        try {
            $this->graph()->get('act_111/insights', [], self::TOKEN_ANA);
            $this->fail('the limit is thrown');
        } catch (GraphException $e) {
            $this->assertTrue($e->rateLimited());
        }
        Sleep::assertNeverSlept();
        $this->assertNull(Graph::pausedUntil(), 'one token or account at its limit does not pause the app');
        $this->assertSame(['data' => []], $this->graph()->get('act_222/insights', [], self::TOKEN_BEN));
        $this->assertCount(2, $this->graphCalls);
    }

    public function test_374_2_a_reconnect_is_not_refused_by_the_pause(): void
    {
        $user = $this->user('Marketing', 'ana@example.test');
        $this->fakeGraph();
        Cache::put(Graph::PAUSE_KEY . '999000', now()->addMinutes(4)->timestamp, 300);

        // Any other call waits for the pause ...
        try {
            $this->graph()->get('act_111/insights', [], self::TOKEN_ANA);
            $this->fail('refused while paused');
        } catch (GraphException $e) {
            $this->assertStringContainsString('calls paused until', $e->getMessage());
        }
        // ... but the code exchange, debug_token and the rest of the connect are sent, so the one-time code is not lost.
        $c = app(\App\Services\MetaAds\Connections::class)->connect($user->id, 'one-time-code');

        $this->assertSame('Ana Facebook', $c['fb_user_name']);
        $this->assertSame(['oauth/access_token', 'oauth/access_token', 'debug_token', 'me', 'me/adaccounts'], $this->graphCalls);
    }

    public function test_374_2_a_per_ad_account_limit_does_not_pause_the_app(): void
    {
        // 80004 on one ad account, its retries included, then another account is asked at once.
        $this->fakeAnswers(...array_merge(array_fill(0, Graph::TRIES, [self::error(80004, 'There have been too many calls to this ad-account'), 400]), [[['data' => []]]]));

        try {
            $this->graph()->get('act_111/insights', [], self::TOKEN_ANA);
            $this->fail('the limit is thrown after its retries');
        } catch (GraphException $e) {
            $this->assertSame(80004, $e->graphCode);
        }
        $this->assertNull(Graph::pausedUntil(), 'one ad account at its limit does not pause the app');
        $this->assertSame(['data' => []], $this->graph()->get('act_222/insights', [], self::TOKEN_ANA));
        $this->assertCount(Graph::TRIES + 1, $this->graphCalls);
    }

    // ---- Item 3: Sync now guard ----

    private function syncRow(string $status, string $createdAt, ?string $finishedAt = null, ?int $userId = null): int
    {
        return DB::table('upload_logs')->insertGetId([
            'type' => 'ads_manager_api', 'disk' => 'api', 'path' => 'meta', 'original_name' => 'Meta API 2026-12-07 to 2026-12-13',
            'status' => $status, 'user_id' => $userId, 'started_at' => self::DATE . ' ' . $createdAt,
            'finished_at' => $finishedAt === null ? null : self::DATE . ' ' . $finishedAt,
            'created_at' => self::DATE . ' ' . $createdAt, 'updated_at' => self::DATE . ' ' . $createdAt,
        ]);
    }

    private function syncRows(): int
    {
        return DB::table('upload_logs')->where('type', 'ads_manager_api')->count();
    }

    private function asSyncer(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, ['111']);
        $this->fakeGraph(insights: ['111' => []]);
        $this->actingAs($ana);
    }

    public function test_374_3_sync_now_is_disabled_and_refused_while_a_sync_is_processing(): void
    {
        $this->asSyncer();
        $this->syncRow('processing', '13:25:00');

        $html = $this->get('/ads_manager/report')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<button[^>]*id="meta-sync-now"[^>]*disabled>Sync now</button>#', $html);
        $this->assertStringContainsString('A Meta sync is running. Sync now can run again 15 min after it ends.', $html);

        $this->post('/ads_manager/meta/sync')->assertRedirect('/ads_manager/report')
            ->assertSessionHasErrors(['meta' => 'A Meta sync is running. Sync now can run again 15 min after it ends.']);
        $this->assertSame(1, $this->syncRows(), 'the endpoint queues nothing');
    }

    public function test_374_3_sync_now_waits_15_minutes_after_a_sync_ended(): void
    {
        $this->asSyncer();
        $this->syncRow('done', '13:10:00', '13:21:30');

        $this->get('/ads_manager/report')->assertOk()
            ->assertSee('The last Meta sync ended less than 15 min ago. Sync now can run again at 1:36 PM.');
        $this->post('/ads_manager/meta/sync')->assertSessionHasErrors('meta');
        $this->assertSame(1, $this->syncRows());

        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:36:31', 'Asia/Manila'));
        $html = $this->get('/ads_manager/report')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('#id="meta-sync-now"[^>]*\sdisabled>#', $html);
        $this->assertStringNotContainsString('id="meta-sync-blocked"', $html);
        $this->post('/ads_manager/meta/sync', ['from' => self::DATE, 'to' => self::DATE])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->syncRows());
    }

    public function test_374_3_a_scheduled_sync_skips_a_running_one_but_not_the_15_minutes_after_it(): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts(['111']);
        Sync::setSchedule('13:35,13:50');
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, ['111']);
        $this->fakeGraph(insights: ['111' => []]);
        $id = $this->syncRow('processing', '13:30:00', null, $this->user('Marketing - OIC', 'oic@example.test')->id);

        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:35', 'Asia/Manila'));
        $this->artisan('meta-ads:sync', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame(1, $this->syncRows(), 'a Sync now still processing: the schedule time is skipped');

        DB::table('upload_logs')->where('id', $id)->update(['status' => 'done', 'finished_at' => self::DATE . ' 13:45:00']);
        Carbon::setTestNow(Carbon::parse(self::DATE . ' 13:50', 'Asia/Manila'));
        $this->artisan('meta-ads:sync', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame(2, $this->syncRows(), '5 minutes after a sync ended, the scheduled one still runs');
    }
}
