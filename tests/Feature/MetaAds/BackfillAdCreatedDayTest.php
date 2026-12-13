<?php

namespace Tests\Feature\MetaAds;

use App\Services\MetaAds\Sync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Spec 352 S-352.4: `ads:backfill-created-day` fills ad_catalog.ad_created_day of the rows without it, by ad id, 50 per
 * Meta call, through the sync's connections and tokens. Dry run by default (counts only); --write writes. Bounded by
 * --limit, resumable by --after (row id), with a pause between calls. Meta is faked; made-up ad ids.
 */
class BackfillAdCreatedDayTest extends MetaAdsTestCase
{
    /** @var array<int, array{path: string, ids: array<int, string>, token: string, fields: string}> */
    private array $asked = [];

    /** account => (ad id => created_time) */
    private array $meta = [];

    /** Answers with an error (code) on these call numbers (1-based). */
    private array $failOn = [];

    /** account => Graph error code answered to every call of that account. */
    private array $accountError = [];

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $req) {
            $path = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $filter = json_decode((string) ($q['filtering'] ?? '[]'), true)[0] ?? [];
            $this->asked[] = ['path' => $path, 'ids' => $filter['value'] ?? [], 'token' => trim(str_replace('Bearer', '', $req->header('Authorization')[0] ?? '')),
                'fields' => (string) ($q['fields'] ?? ''), 'field' => $filter['field'] ?? null];
            if (in_array(count($this->asked), $this->failOn, true)) {
                return Http::response(['error' => ['message' => 'User request limit reached', 'type' => 'OAuthException', 'code' => 17]], 400);
            }
            if (preg_match('#^act_(\d+)/ads$#', $path, $m) && isset($this->accountError[$m[1]])) {
                $code = $this->accountError[$m[1]];

                return Http::response(['error' => ['message' => 'Error '.$code, 'type' => 'OAuthException', 'code' => $code]], $code === 190 ? 401 : 400);
            }
            if (preg_match('#^act_(\d+)/ads$#', $path, $m)) {
                $out = [];
                foreach ($filter['value'] ?? [] as $id) {
                    if (isset($this->meta[$m[1]][$id])) {
                        $out[] = ['id' => $id, 'created_time' => $this->meta[$m[1]][$id]];
                    }
                }

                return Http::response(['data' => $out]);
            }

            return Http::response(['error' => ['message' => 'unexpected '.$path, 'code' => 100]], 400);
        });
    }

    /** $n catalog rows with ad ids 9000001.. (no creation day), plus one row that has it already. */
    private function rows(int $n): void
    {
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = ['ad_id' => (string) (9000000 + $i), 'first_started' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('ad_catalog')->insert($chunk);
        }
        DB::table('ad_catalog')->insert(['ad_id' => '8000001', 'first_started' => '2026-10-01', 'ad_created_day' => '2026-09-30', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function ready(array $accounts = ['111', '222']): void
    {
        Sync::setAccounts($accounts);
        $this->connect($this->user('Marketing', 'ana@example.test'), self::TOKEN_ANA, $accounts);
    }

    private function run352(array $options = []): array
    {
        $code = Artisan::call('ads:backfill-created-day', $options);

        return [$code, Artisan::output()];
    }

    private function filled(): array
    {
        return DB::table('ad_catalog')->whereNotNull('ad_created_day')->where('ad_id', '!=', '8000001')->orderBy('ad_id')
            ->pluck('ad_created_day', 'ad_id')->map(fn ($v) => substr((string) $v, 0, 10))->all();
    }

    public function test_S_352_4_dry_run_by_default_prints_counts_only_and_writes_nothing(): void
    {
        $this->ready();
        $this->rows(120);
        for ($i = 1; $i <= 100; $i++) {
            $this->meta[$i % 2 ? '111' : '222'][(string) (9000000 + $i)] = '2026-10-20T20:00:00-0700'; // Manila: Oct 21
        }

        [$code, $out] = $this->run352(['--pause' => 0]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Rows to fill: 120', $out);
        $this->assertStringContainsString('Found: 100', $out);
        $this->assertStringContainsString('Not found: 20', $out);
        $this->assertStringContainsString('Dry run', $out);
        $this->assertSame([], $this->filled());
        // 50 per call: 3 batches; each batch asks 111 first, then 222 for what 111 did not have.
        $this->assertSame(6, count($this->asked));
        foreach ($this->asked as $a) {
            $this->assertLessThanOrEqual(50, count($a['ids']));
            $this->assertSame('ad.id', $a['field']);
            $this->assertSame(self::TOKEN_ANA, $a['token']);
            $this->assertStringContainsString('created_time', $a['fields']);
        }
        $this->assertSame(['act_111/ads', 'act_222/ads'], array_values(array_unique(array_column($this->asked, 'path'))));
    }

    public function test_S_352_4_write_fills_the_manila_day_and_never_touches_a_row_that_has_one(): void
    {
        $this->ready();
        $this->rows(3);
        $this->meta['111'] = ['9000001' => '2026-10-20T20:00:00-0700', '9000002' => '2026-10-20T15:59:00+0000', '8000001' => '2026-11-30T10:00:00+0800'];
        $this->meta['222'] = ['9000003' => '2026-10-21T00:10:00+0800'];

        [$code, $out] = $this->run352(['--write' => true, '--pause' => 0]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Written: 3', $out);
        $this->assertSame(['9000001' => '2026-10-21', '9000002' => '2026-10-20', '9000003' => '2026-10-21'], $this->filled());
        $this->assertSame('2026-09-30', substr((string) DB::table('ad_catalog')->where('ad_id', '8000001')->value('ad_created_day'), 0, 10));
        $this->assertNotContains('8000001', array_merge(...array_column($this->asked, 'ids')), 'a row with a day is not asked');
    }

    public function test_S_352_4_pauses_between_calls_and_is_bounded_by_the_limit(): void
    {
        $this->ready(['111']);
        $this->rows(160);

        [, $out] = $this->run352(['--limit' => 100, '--pause' => 1500]);

        $this->assertStringContainsString('Rows to fill: 100', $out);
        $this->assertSame(2, count($this->asked), '100 rows = 2 calls of 50');
        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn ($d) => (int) $d->totalMilliseconds === 1500);
        $this->assertStringContainsString('--after='.DB::table('ad_catalog')->where('ad_id', '9000100')->value('id'), $out);
    }

    public function test_S_352_4_resumes_after_a_stop_by_row_id(): void
    {
        $this->ready(['111']);
        $this->rows(150);
        // Ads 1-10 are not at Meta (deleted): they stay without a day, so only --after keeps them from being asked again.
        for ($i = 11; $i <= 150; $i++) {
            $this->meta['111'][(string) (9000000 + $i)] = '2026-10-10T12:00:00+0800';
        }
        // The second call is refused (rate limit, after the Graph client's own tries): the run stops there.
        $this->failOn = [2, 3, 4, 5];

        [$code, $out] = $this->run352(['--write' => true, '--pause' => 0]);

        $this->assertSame(1, $code);
        $this->assertCount(40, $this->filled(), 'the first batch is written');
        $lastId = DB::table('ad_catalog')->where('ad_id', '9000050')->value('id');
        $this->assertStringContainsString('--after='.$lastId, $out);

        $this->failOn = [];
        $this->asked = [];
        $this->travel(6)->minutes(); // spec 374: the rate limit (17) paused the app's Graph calls for 5 minutes
        [$code2] = $this->run352(['--write' => true, '--pause' => 0, '--after' => $lastId]);

        $this->assertSame(0, $code2);
        $this->assertCount(140, $this->filled());
        $this->assertNotContains('9000001', array_merge(...array_column($this->asked, 'ids')), 'resumed after the last done row');
        $this->assertCount(2, $this->asked, 'rows 51-150: two calls');
    }

    /** Review fix-up 3: a permanent error on one account (no permission) skips that account; the others go on. */
    public function test_S_352_4_a_permanent_error_on_one_account_skips_it_and_the_run_goes_on(): void
    {
        $this->ready();
        $this->rows(60);
        $this->accountError['111'] = 200;
        for ($i = 1; $i <= 60; $i++) {
            $this->meta['222'][(string) (9000000 + $i)] = '2026-10-10T12:00:00+0800';
        }

        [$code, $out] = $this->run352(['--write' => true, '--pause' => 0]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Skipped act_111', $out);
        $this->assertCount(60, $this->filled());
        $this->assertSame(1, count(array_filter($this->asked, fn ($a) => $a['path'] === 'act_111/ads')), 'asked once, then left out for the rest of the run');
        $this->assertSame(2, count(array_filter($this->asked, fn ($a) => $a['path'] === 'act_222/ads')));
    }

    public function test_S_352_4_an_expired_token_stops_the_run(): void
    {
        $this->ready();
        $this->rows(60);
        $this->accountError['111'] = 190;

        [$code, $out] = $this->run352(['--write' => true, '--pause' => 0]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Stopped', $out);
        $this->assertStringContainsString('--after=0', $out);
        $this->assertSame(['act_111/ads'], array_column($this->asked, 'path'));
    }

    public function test_S_352_4_without_a_usable_connection_nothing_is_asked(): void
    {
        $this->rows(5);

        [$code, $out] = $this->run352(['--pause' => 0]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No connected ad account', $out);
        $this->assertSame([], $this->asked);
    }
}
