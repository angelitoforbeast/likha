<?php

namespace Tests\Feature\Checker1;

use Illuminate\Support\Facades\DB;

/**
 * Spec 394 S-394.3: the Checker 1 page reads (grid, Idle Summary, AI Checker Logs) answer the site pages' rows and
 * counts for the same made-up data, paged, for whom the menu shows the page, as the signed site user.
 */
class PageReadsTest extends Checker1GatewayTestCase
{
    private function data(string $key, array $params, $as): array
    {
        $r = $this->pageRead($key, $params, $as);
        $r->assertOk();
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $j = $r->json();
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($j));
        $this->assertSame($key, $j['key']);

        return $j;
    }

    public function test_S_394_3_the_grid_matches_the_site_page(): void
    {
        $ids = $this->madeUpDay();
        $user = $this->userOf('likha');
        $web = $this->actingAs($user)->get('/encoder/checker_1');
        auth()->forgetGuards();

        $j = $this->data('checker1', [], $user);
        $d = $j['data'];
        $this->assertSame('2026-12-10', $d['date']);
        $this->assertSame($web->viewData('statusCounts'), $d['counts']);
        $this->assertSame($web->viewData('pages')->all(), $d['pages']);
        $this->assertSame(collect($web->viewData('records')->items())->pluck('id')->all(), array_column($d['rows'], 'id'));
        $this->assertSame(['rows' => 5, 'capped' => false], $j['meta']);

        $row = $d['rows'][array_search($ids['cannot'], array_column($d['rows'], 'id'))];
        $this->assertSame(['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY', 'STATUS', 'ITEM_NAME', 'COD'], array_keys($row['values']));
        $this->assertSame('CANNOT PROCEED', $row['values']['STATUS']);
        $this->assertSame($this->token($ids['cannot']), $row['updated_at']);
        $this->assertSame(['PROVINCE'], $row['red']);

        // Filters, as the page's.
        foreach ([['PAGE' => self::L, 'status_filter' => 'BLANK'], ['checker' => '__TO_FIX__'], ['status_filter' => 'INCOMPLETE'], ['date' => '2026-12-09']] as $f) {
            $web = $this->actingAs($user)->get('/encoder/checker_1?' . http_build_query($f));
            auth()->forgetGuards();
            $d = $this->data('checker1', $f, $user)['data'];
            $records = $web->viewData('records');
            $this->assertSame(collect(method_exists($records, 'items') ? $records->items() : $records)->pluck('id')->all(), array_column($d['rows'], 'id'), json_encode($f));
            $this->assertSame($web->viewData('statusCounts'), $d['counts']);
            $this->assertSame($web->viewData('pages')->all(), $d['pages']);
        }
    }

    public function test_S_394_3_the_grid_pages_and_hides_what_the_role_does_not_see(): void
    {
        $made = [];
        for ($i = 0; $i < 55; $i++) $made[] = $this->order(self::L);
        $encoder = $this->userOf('likha', 'Data Encoder');

        $one = $this->data('checker1', [], $encoder)['data'];
        $two = $this->data('checker1', ['page' => '2'], $encoder)['data'];

        $this->assertSame([55, 2, 50, 5], [$one['total'], $one['last_page'], count($one['rows']), count($two['rows'])]);
        $this->assertSame(array_reverse($made), array_merge(array_column($one['rows'], 'id'), array_column($two['rows'], 'id')));
        $this->assertSame(['FULL NAME', 'PHONE NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY', 'STATUS'], $one['columns']);
        $this->assertArrayNotHasKey('COD', $one['rows'][0]['values']);
        $this->assertArrayNotHasKey('status_logs', $one['rows'][0]);
        $this->assertFalse($one['show_status_logs']);
    }

    public function test_S_394_3_refusals(): void
    {
        $this->order(self::L);
        $this->assertSame(['v' => 1, 'error' => 'not_found'], $this->pageRead('no-such-page', [], $this->userOf('likha'))->assertStatus(404)->json());
        $this->assertSame(['v' => 1, 'error' => 'filters'], $this->pageRead('checker1', [], null)->assertStatus(422)->json());
        $this->assertSame(['v' => 1, 'error' => 'actor'], $this->pageRead('checker1', [], $this->userOf('likha', 'Accounting'))->assertStatus(403)->json());
        $this->assertSame(['v' => 1, 'error' => 'filters'], $this->pageRead('checker1', ['checker' => 'x'], $this->userOf('likha'))->assertStatus(422)->json());
        $this->assertSame(['v' => 1, 'error' => 'filters'], $this->pageRead('checker1', ['night_step' => '3'], $this->userOf('likha'))->assertStatus(422)->json());
    }

    public function test_S_394_3_idle_summary_matches_the_site_page(): void
    {
        $this->order(self::L, ['status_logs' => "2026-12-09 09:00:00|Ana|PROCEED\n2026-12-09 09:04:00|Ana|ODZ\n2026-12-10 10:00:00|Ben|PROCEED", 'ts_date' => '2026-12-08']);
        $this->order(self::L, ['status_logs' => "[2026-12-10 11:00:00] Ana changed STATUS: x\n2026-11-01 09:00:00|Old|PROCEED", 'ts_date' => '2026-12-10']);
        $user = $this->userOf('likha');

        $web = $this->actingAs($user)->get('/encoder/checker_1/idle-summary?start=2026-12-08&end=2026-12-10');
        auth()->forgetGuards();
        $d = $this->data('checker1-idle-summary', ['start' => '2026-12-08', 'end' => '2026-12-10'], $user)['data'];

        $this->assertSame($web->viewData('dates'), $d['dates']);
        $this->assertSame($web->viewData('prettyDates'), $d['pretty_dates']);
        $this->assertSame($web->viewData('users'), $d['users']);
        $this->assertSame($web->viewData('byUserDate'), $d['by_user_date']);
        $this->assertSame($web->viewData('thresholds'), $d['thresholds']);
        $this->assertSame($web->viewData('shift'), $d['shift']);
        $this->assertSame(['Ana', 'Ben'], $d['users']);

        $this->assertSame(['v' => 1, 'error' => 'filters'], $this->pageRead('checker1-idle-summary', ['start' => '2026-10-01', 'end' => '2026-12-10'], $user)->json());
    }

    public function test_S_394_3_ai_checker_logs_match_the_site_page_and_never_prune(): void
    {
        $at = fn (string $t) => $t; // stored in the app's time zone (Manila), as the app writes them
        foreach ([['b1', 'fixed', '2026-12-10 08:00:00', self::L], ['b1', 'failed', '2026-12-10 08:01:30', 'Shop M'], [null, 'partial', '2026-12-10 09:00:00', self::L], [null, 'fixed', '2026-08-01 09:00:00', self::L]] as [$batch, $outcome, $t, $page]) {
            DB::table('ai_checker_logs')->insert(['user_name' => 'Ana', 'source' => $batch ? 'batch' : 'single', 'batch_id' => $batch, 'batch_total' => $batch ? 3 : null,
                'page' => $page, 'item' => 'Serum', 'final_code' => 'R1', 'outcome' => $outcome, 'duration_ms' => 1500, 'created_at' => $at($t), 'updated_at' => $at($t)]);
        }
        $user = $this->userOf('likha');

        $d = $this->data('checker1-ai-logs', [], $user)['data'];
        $this->assertSame(4, DB::table('ai_checker_logs')->count(), 'a read prunes nothing');
        $web = $this->actingAs($user)->get('/encoder/checker_1/ai-checker/logs');

        $b = $web->viewData('batches')->first();
        $this->assertSame([['batch_id' => 'b1', 'user_name' => 'Ana', 'pages' => [self::L, 'Shop M'], 'target' => 3, 'processed' => 2, 'fixed' => 1, 'partial' => 0, 'failed' => 1,
            'started_at' => '2026-12-10 08:00', 'finished_at' => '2026-12-10 08:01', 'seconds' => 90, 'avg_ms' => 1500.0]], $d['batches']); // 398: the 393 envelope keeps a float's .0
        $this->assertSame([(int) $b->processed, (int) $b->fixed, (int) $b->failed], [$d['batches'][0]['processed'], $d['batches'][0]['fixed'], $d['batches'][0]['failed']]);
        $this->assertSame($web->viewData('singles')->pluck('id')->all(), array_column($d['rows'], 'id'));
        $this->assertSame(['partial', '2026-12-10 09:00'], [$d['rows'][0]['outcome'], $d['rows'][0]['at']]);

        auth()->forgetGuards();
        $this->assertSame(['v' => 1, 'error' => 'actor'], $this->pageRead('checker1-ai-logs', [], $this->userOf('likha', 'Data Encoder'))->assertStatus(403)->json());
    }
}
