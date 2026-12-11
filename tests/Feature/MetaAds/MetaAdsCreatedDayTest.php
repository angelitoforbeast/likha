<?php

namespace Tests\Feature\MetaAds;

use App\Jobs\ProcessAdsManagerReportsUpload;
use App\Models\UploadLog;
use App\Services\MetaAds\Insights;
use App\Services\MetaAds\Sync;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Spec 352 S-352.1 and S-352.2: the Meta sync keeps each ad's creation day (created_time, in Manila) on its ad_catalog
 * row, and lists the ads created within the sync's days, so an ad created but not yet spending has a row. Every Meta
 * answer is faked here (Http::preventStrayRequests in the base); made-up ids and names.
 */
class MetaAdsCreatedDayTest extends MetaAdsTestCase
{
    private const D1 = '2026-11-10';

    private const D2 = '2026-11-11';

    /** @var array<int, array{path: string, query: array}> */
    private array $calls = [];

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
        ]);
    }

    /**
     * Fake Graph. $insights: account => day => rows. $ads: account => ad details; the `ad.id IN` call answers the asked
     * ids, the created-time call answers the ads created inside its bounds ($honour = false: every ad, as if Meta
     * ignored the filter, with a next page). $createdError: account => Graph error code for the created-time call.
     */
    private function graph(array $insights = [], array $ads = [], bool $honour = true, array $createdError = []): void
    {
        Http::fake(function (Request $req) use ($insights, $ads, $honour, $createdError) {
            $path = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $this->calls[] = ['path' => $path, 'query' => $q];

            if (preg_match('#^act_(\d+)/insights$#', $path, $m)) {
                $day = json_decode((string) ($q['time_range'] ?? ''), true)['since'] ?? '';

                return Http::response(['data' => $insights[$m[1]][$day] ?? []]);
            }
            if (preg_match('#^act_(\d+)/ads$#', $path, $m)) {
                $acc = $m[1];
                $filter = json_decode((string) ($q['filtering'] ?? '[]'), true) ?: [];
                if (($filter[0]['field'] ?? '') === 'ad.id') {
                    return Http::response(['data' => array_values(array_filter($ads[$acc] ?? [], fn ($a) => in_array($a['id'], $filter[0]['value'], true)))]);
                }
                if (isset($createdError[$acc])) {
                    return Http::response(['error' => ['message' => 'Invalid parameter', 'type' => 'OAuthException', 'code' => $createdError[$acc]]], 400);
                }
                if (($q['after'] ?? '') === 'page2') {
                    return Http::response(['data' => []]);
                }
                $bounds = [];
                foreach ($filter as $f) {
                    if (($f['field'] ?? '') === 'ad.created_time') {
                        $bounds[$f['operator']] = (int) $f['value'];
                    }
                }
                $rows = array_values(array_filter($ads[$acc] ?? [], function ($a) use ($bounds, $honour) {
                    if (! $honour) {
                        return true;
                    }
                    $t = isset($a['created_time']) ? strtotime($a['created_time']) : null;

                    return $t !== null && $t > ($bounds['GREATER_THAN'] ?? PHP_INT_MAX) && $t < ($bounds['LESS_THAN'] ?? 0);
                }));

                return Http::response(['data' => $rows] + ($honour ? [] : ['paging' => ['next' => "https://graph.facebook.com/v25.0/act_{$acc}/ads?after=page2"]]));
            }

            return Http::response(['error' => ['message' => 'unexpected '.$path, 'code' => 100]], 400);
        });
    }

    private function ready(array $accounts = ['111']): void
    {
        Sync::setWriteMode(true);
        Sync::setAccounts($accounts);
        $ana = $this->user('Marketing', 'ana@example.test');
        $this->connect($ana, self::TOKEN_ANA, $accounts);
        $this->actingAs($ana);
    }

    private function sync(string $from = self::D1, string $to = self::D2): UploadLog
    {
        $this->post('/ads_manager/meta/sync', ['from' => $from, 'to' => $to])->assertRedirect('/ads_manager/report');

        return UploadLog::where('type', Sync::LOG_TYPE)->orderByDesc('id')->firstOrFail();
    }

    /** An ad detail with its created_time and named ad set and campaign. */
    private static function created(string $ad, string $createdTime, array $extra = []): array
    {
        return self::adDetail($ad, array_replace_recursive([
            'created_time' => $createdTime,
            'adset' => ['name' => 'Set of '.$ad],
            'campaign' => ['name' => 'Campaign of '.$ad],
        ], $extra));
    }

    private function catalogRow(string $ad): ?array
    {
        $r = DB::table('ad_catalog')->where('ad_id', $ad)->first();

        return $r === null ? null : (array) $r;
    }

    /** @return array<int, array{path: string, query: array}> the created-time list calls */
    private function createdCalls(?string $acc = null): array
    {
        return array_values(array_filter($this->calls, function ($c) use ($acc) {
            $f = json_decode((string) ($c['query']['filtering'] ?? '[]'), true)[0]['field'] ?? '';

            return preg_match('#^act_(\d+)/ads$#', $c['path'], $m) && ($acc === null || $m[1] === $acc) && $f !== 'ad.id';
        }));
    }

    /** @return array<int, array<int, string>> the ids of each `ad.id IN` call */
    private function idCalls(): array
    {
        $out = [];
        foreach ($this->calls as $c) {
            $f = json_decode((string) ($c['query']['filtering'] ?? '[]'), true)[0] ?? [];
            if (str_ends_with($c['path'], '/ads') && ($f['field'] ?? '') === 'ad.id') {
                $out[] = $f['value'];
            }
        }

        return $out;
    }

    // ── S-352.1 ──────────────────────────────────────────────────────────

    public function test_S_352_1_the_existing_ads_call_asks_created_time_and_the_catalog_keeps_the_manila_creation_day(): void
    {
        $this->assertContains('created_time', explode(',', preg_replace('/\{[^}]*\}/', '', Insights::AD_FIELDS)), 'a top-level field of the ad');
        $this->ready();
        // Created 2026-11-08 09:30 in Los Angeles = 2026-11-09 01:30 in Manila: the day is Nov 9, not the account's Nov 8.
        // (Before the sync's days, so its detail comes from the existing `ad.id IN` call.)
        $this->graph(
            insights: ['111' => [self::D1 => [self::insight('111', 'a1', self::D1, 100)], self::D2 => [self::insight('111', 'a1', self::D2, 120)]]],
            ads: ['111' => [self::created('a1', '2026-11-08T09:30:00-0800')]],
        );

        $log = $this->sync();

        $this->assertSame('done', $log->status);
        $row = $this->catalogRow('a1');
        $this->assertSame('2026-11-09', substr((string) $row['ad_created_day'], 0, 10));
        $this->assertSame(self::D1, substr((string) $row['first_started'], 0, 10));
        $idCalls = array_values(array_filter($this->calls, fn ($c) => ($c['query']['filtering'] ?? '') !== '' && str_contains($c['query']['filtering'], '"ad.id"')));
        $this->assertCount(1, $idCalls, 'one ad detail call, as before');
        $this->assertContains('created_time', explode(',', preg_replace('/\{[^}]*\}/', '', $idCalls[0]['query']['fields'])));
    }

    public function test_S_352_1_created_time_near_midnight_with_other_offsets_is_converted_to_the_manila_day(): void
    {
        $this->ready();
        $cases = [
            'm1' => ['2026-11-09T15:59:59+0000', '2026-11-09'], // 23:59:59 Manila
            'm2' => ['2026-11-09T16:00:00+0000', '2026-11-10'], // 00:00:00 Manila
            'm3' => ['2026-11-10T23:30:00+0800', '2026-11-10'],
            'm4' => ['2026-11-10T08:05:00-0500', '2026-11-10'], // 21:05 Manila
            'm5' => ['2026-11-10T11:30:00-0500', '2026-11-11'], // 00:30 Manila next day
        ];
        $insights = $details = [];
        foreach ($cases as $ad => [$time]) {
            $insights[] = self::insight('111', $ad, self::D2, 10);
            $details[] = self::created($ad, $time);
        }
        $this->graph(insights: ['111' => [self::D2 => $insights]], ads: ['111' => $details]);

        $this->sync(self::D2, self::D2);

        foreach ($cases as $ad => [$time, $day]) {
            $this->assertSame($day, substr((string) $this->catalogRow($ad)['ad_created_day'], 0, 10), "{$ad} {$time}");
        }
    }

    public function test_S_352_1_a_stored_creation_day_is_never_overwritten_with_null_by_the_sync_or_an_upload(): void
    {
        DB::table('ad_catalog')->insert(['ad_id' => 'a1', 'ad_created_day' => '2026-11-01', 'first_started' => '2026-11-02',
            'created_at' => now(), 'updated_at' => now()]);
        $this->ready();
        // Meta answers without created_time (or with one that is not a time).
        $this->graph(
            insights: ['111' => [self::D1 => [self::insight('111', 'a1', self::D1, 50), self::insight('111', 'a2', self::D1, 60)]]],
            ads: ['111' => [self::adDetail('a1'), self::adDetail('a2', ['created_time' => 'yesterday'])]],
        );

        $this->sync(self::D1, self::D1);
        $this->assertSame('2026-11-01', substr((string) $this->catalogRow('a1')['ad_created_day'], 0, 10));
        $this->assertNull($this->catalogRow('a2')['ad_created_day'], 'a value that is not a time is not stored');

        // An upload row (no creation day in the export) keeps it too.
        (new ProcessAdsManagerReportsUpload(''))->importRows([[
            'day' => self::D2, 'ad_id' => 'a1', 'page_name' => 'Page P1', 'campaign_id' => 'ca1', 'ad_set_id' => 'asa1', 'amount_spent_php' => 70.0,
        ]]);
        $this->assertSame('2026-11-01', substr((string) $this->catalogRow('a1')['ad_created_day'], 0, 10));
    }

    // ── S-352.2 ──────────────────────────────────────────────────────────

    public function test_S_352_2_an_ad_created_in_the_sync_days_without_spend_gets_a_catalog_row_with_no_first_started(): void
    {
        $this->ready();
        $this->graph(
            insights: ['111' => [self::D1 => [self::insight('111', 'a1', self::D1, 100)]]],
            ads: ['111' => [
                self::created('a1', '2026-10-01T10:00:00+0800'),
                self::created('n1', '2026-11-11T21:15:00+0800', ['creative' => ['title' => 'Bagong headline n1']]),
            ]],
        );

        $log = $this->sync();

        $this->assertSame('done', $log->status);
        $row = $this->catalogRow('n1');
        $this->assertNotNull($row, 'the created, not yet spending ad has a row');
        $this->assertSame(
            ['n1', 'asn1', 'Set of n1', 'cn1', 'Campaign of n1', 'Bagong headline n1', '111', 'Page P1', self::D2, null, null],
            [$row['ad_id'], $row['ad_set_id'], $row['ad_set_name'], $row['campaign_id'], $row['campaign_name'], $row['ad_name'],
                $row['account_id'], $row['page_name'], substr((string) $row['ad_created_day'], 0, 10), $row['first_started'], $row['first_spend_day']],
        );
        $this->assertSame(0, DB::table('ads_manager_reports')->where('ad_id', 'n1')->count(), 'no report row is made up');
        $this->assertSame(1, DB::table('ads_manager_reports')->where('ad_id', 'a1')->count());
    }

    public function test_S_352_2_the_created_list_asks_each_connected_account_once_with_the_created_time_bounds_of_the_sync_days(): void
    {
        $this->ready(['111', '222']);
        $this->graph(ads: ['111' => [self::created('n1', '2026-11-10T08:00:00+0800')], '222' => [self::created('n2', '2026-11-11T08:00:00+0800')]]);

        $this->sync();

        foreach (['111', '222'] as $acc) {
            $calls = $this->createdCalls($acc);
            $this->assertCount(1, $calls, "act_{$acc}: one created-time list per sync");
            $q = $calls[0]['query'];
            $this->assertSame(Insights::AD_FIELDS, $q['fields'], 'the same fields as the ad detail call');
            $this->assertSame([
                ['field' => 'ad.created_time', 'operator' => 'GREATER_THAN', 'value' => Carbon::parse(self::D1.' 00:00:00', 'Asia/Manila')->timestamp - 1],
                ['field' => 'ad.created_time', 'operator' => 'LESS_THAN', 'value' => Carbon::parse('2026-11-12 00:00:00', 'Asia/Manila')->timestamp],
            ], json_decode($q['filtering'], true));
        }
        $this->assertSame(self::D1, substr((string) $this->catalogRow('n1')['ad_created_day'], 0, 10));
        $this->assertSame(self::D2, substr((string) $this->catalogRow('n2')['ad_created_day'], 0, 10));
    }

    public function test_S_352_2_extra_meta_calls_per_sync_are_one_list_per_account_and_listed_ads_are_not_asked_again(): void
    {
        $this->ready();
        // n1 is created in the range and spends on D2: its detail comes from the created list, not a second call.
        $this->graph(
            insights: ['111' => [self::D1 => [self::insight('111', 'a1', self::D1, 10)], self::D2 => [self::insight('111', 'a1', self::D2, 10), self::insight('111', 'n1', self::D2, 30)]]],
            ads: ['111' => [self::created('a1', '2026-09-01T08:00:00+0800'), self::created('n1', '2026-11-10T13:00:00+0800')]],
        );

        $this->sync();

        $byPath = array_count_values(array_column($this->calls, 'path'));
        ksort($byPath);
        $this->assertSame(['act_111/ads' => 2, 'act_111/insights' => 2], $byPath, 'insights per day, one created list, one detail call for a1 only');
        $this->assertSame([['a1']], $this->idCalls());
        $this->assertSame([self::D2, self::D1], [substr((string) $this->catalogRow('n1')['first_started'], 0, 10), substr((string) $this->catalogRow('n1')['ad_created_day'], 0, 10)]);
    }

    public function test_S_352_2_a_created_ad_already_known_only_gets_its_creation_day_when_missing(): void
    {
        DB::table('ad_catalog')->insert([
            // Known from AdGroups (ids only): gets the day, the rest stays as it is.
            ['ad_id' => 'k1', 'ad_set_id' => 'old-set', 'ad_set_name' => null, 'campaign_id' => 'old-camp', 'campaign_name' => null,
                'page_name' => null, 'ad_name' => null, 'account_id' => null, 'first_started' => null, 'ad_created_day' => null, 'created_at' => now(), 'updated_at' => now()],
            // Already has a creation day: not changed.
            ['ad_id' => 'k2', 'ad_set_id' => 'ask2', 'ad_set_name' => 'Kept set', 'campaign_id' => 'ck2', 'campaign_name' => 'Kept campaign',
                'page_name' => 'Page P1', 'ad_name' => 'Kept', 'account_id' => null, 'first_started' => '2026-11-10', 'ad_created_day' => '2026-11-09', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->ready();
        $this->graph(ads: ['111' => [self::created('k1', '2026-11-11T09:00:00+0800'), self::created('k2', '2026-11-10T09:00:00+0800')]]);

        $this->sync();

        $this->assertSame(2, DB::table('ad_catalog')->count(), 'no second row');
        $k1 = $this->catalogRow('k1');
        $this->assertSame([self::D2, 'old-set', null, 'old-camp', null, null, null], [substr((string) $k1['ad_created_day'], 0, 10),
            $k1['ad_set_id'], $k1['ad_set_name'], $k1['campaign_id'], $k1['campaign_name'], $k1['page_name'], $k1['first_started']]);
        $k2 = $this->catalogRow('k2');
        $this->assertSame(['2026-11-09', 'Kept set', 'Kept campaign', 'Kept'], [substr((string) $k2['ad_created_day'], 0, 10), $k2['ad_set_name'], $k2['campaign_name'], $k2['ad_name']]);
    }

    public function test_S_352_2_if_meta_ignores_the_filter_no_ad_outside_the_days_is_written_and_no_further_page_is_read(): void
    {
        $this->ready();
        $this->graph(ads: ['111' => [
            self::created('n1', '2026-11-10T08:00:00+0800'),
            self::created('far', '2025-01-05T08:00:00+0800'),
        ]], honour: false);

        $log = $this->sync();

        $this->assertSame('done', $log->status, 'the report sync itself is not affected');
        $this->assertNull($this->catalogRow('far'));
        $this->assertSame('2026-11-10', substr((string) $this->catalogRow('n1')['ad_created_day'], 0, 10), 'an ad inside the days is still checked and kept');
        $this->assertCount(1, $this->createdCalls(), 'the next page is not read: never a broad list');
    }

    /** Review fix-up 2: a list that reaches the 20-page cap stops there and is logged (account and counts only). */
    public function test_S_352_2_the_created_list_stops_at_the_page_cap_with_a_warning(): void
    {
        $this->ready();
        $n = 0;
        Http::fake(function (Request $req) use (&$n) {
            $path = trim(preg_replace('#^/v25\.0#', '', (string) parse_url($req->url(), PHP_URL_PATH)), '/');
            $this->calls[] = ['path' => $path, 'query' => []];
            if (str_ends_with($path, '/insights')) {
                return Http::response(['data' => []]);
            }
            $n++;

            return Http::response(['data' => [self::created('cap'.$n, '2026-11-10T08:00:00+0800')],
                'paging' => ['next' => 'https://graph.facebook.com/v25.0/act_111/ads?after=p'.$n]]);
        });
        \Illuminate\Support\Facades\Log::spy();

        $log = $this->sync();

        $this->assertSame('done', $log->status);
        $this->assertSame(Insights::CREATED_PAGES, $n, 'no page after the cap');
        $this->assertSame(Insights::CREATED_PAGES, DB::table('ad_catalog')->count());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => str_contains($msg, 'page cap')
            && $ctx === ['account' => '111', 'pages' => Insights::CREATED_PAGES, 'ads' => Insights::CREATED_PAGES])->once();
    }

    public function test_S_352_2_a_failed_created_list_does_not_stop_the_report_sync(): void
    {
        $this->ready();
        $this->graph(
            insights: ['111' => [self::D1 => [self::insight('111', 'a1', self::D1, 100)]]],
            ads: ['111' => [self::created('a1', '2026-11-10T08:00:00+0800')]],
            createdError: ['111' => 100],
        );

        $log = $this->sync();

        $this->assertSame(['done', 1], [$log->status, (int) $log->inserted]);
        $this->assertSame(self::D1, substr((string) $this->catalogRow('a1')['ad_created_day'], 0, 10), 'still kept from the ad detail call');
    }

    public function test_S_352_2_untrusted_answers_a_bad_id_or_a_bad_time_write_nothing_and_an_unknown_page_is_kept(): void
    {
        $this->ready();
        $this->graph(ads: ['111' => [
            self::created('n1', '2026-11-10T08:00:00+0800'),
            self::created('12 34', '2026-11-10T08:00:00+0800'),
            self::created('n3', '2026-11-10T08:00:00+0800', ['creative' => ['object_story_spec' => ['page_id' => 'p-unknown']]]),
            self::created('n4', '2026-11-10T08:00:00+0800', ['adset' => ['name' => str_repeat('L', 400)]]),
        ]]);

        $this->sync();

        // Spec 368c amendment 4: an ad of a page not in the page list is kept, as "Page <page id>".
        $this->assertSame(['n1', 'n3', 'n4'], DB::table('ad_catalog')->orderBy('ad_id')->pluck('ad_id')->all());
        $this->assertSame('Page p-unknown', $this->catalogRow('n3')['page_name']);
        $this->assertSame(255, mb_strlen((string) $this->catalogRow('n4')['ad_set_name']), 'cut to the column');
    }
}
