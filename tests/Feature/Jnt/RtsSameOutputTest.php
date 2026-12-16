<?php

namespace Tests\Feature\Jnt;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Tests\Feature\Jnt\Legacy\RtsBefore357;

/**
 * Spec 357, JR2: /jnt_rts gives exactly what it gave before for any valid range (the copy of the base code in
 * Legacy\RtsBefore357 is the standard): the same groups in the same order, the same counts per bucket, percentages and
 * date-range strings, the same donuts and item list, and the same HTML. Once with rts_flags and its index (the
 * migration), once without (the page's own CASEs, as during a deploy before the migration has run).
 */
class RtsSameOutputTest extends RtsTestCase
{
    private const KEYS = ['results', 'full', 'projection', 'itemOptions', 'from', 'to'];

    private function seedFixture(): void
    {
        foreach (array_chunk(RtsFixture::rows(), 500) as $chunk) {
            DB::table('from_jnts')->insert(array_map(fn ($r) => $r + ['status_logs' => '[]'], $chunk));
        }
    }

    /** @return array{data: array, html: string} */
    private function before(string $from, string $to): array
    {
        $request = Request::create('/jnt_rts', 'GET', ['from' => $from, 'to' => $to]);
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => auth()->user());
        $view = (new RtsBefore357())->rtsView($request);
        $this->assertInstanceOf(View::class, $view);
        // The layout reads the path from the current request (/jnt_rts has its own header), as it does for the page.
        $this->app->instance('request', $request);

        return ['data' => self::pick($view->getData()), 'html' => $view->render()];
    }

    /** @return array{data: array, html: string} */
    private function now(string $from, string $to): array
    {
        $res = $this->get('/jnt_rts?' . http_build_query(['from' => $from, 'to' => $to]))->assertOk();
        $data = [];
        foreach (self::KEYS as $k) $data[$k] = $res->viewData($k);

        return ['data' => self::pick($data), 'html' => $res->getContent()];
    }

    private static function pick(array $data): array
    {
        $out = [];
        foreach (self::KEYS as $k) {
            $v = $data[$k] ?? null;
            $out[$k] = $v instanceof \Illuminate\Support\Collection ? $v->all() : $v;
        }

        return $out;
    }

    /** The CSRF token is per session: each request of the test gets its own, which has nothing to do with the page. */
    private static function maskCsrf(string $html): string
    {
        return preg_replace(['/(name="csrf-token" content=")[^"]*"/', '/(name="_token" value=")[^"]*"/'], '$1TOKEN"', $html);
    }

    private function assertSameAsBefore(): void
    {
        foreach (RtsFixture::RANGES as [$from, $to]) {
            $before = $this->before($from, $to);
            $now = $this->now($from, $to);
            $this->assertSame($before['data'], $now['data'], "view data, $from .. $to");
            $this->assertSame(self::maskCsrf($before['html']), self::maskCsrf($now['html']), "HTML, $from .. $to");
        }
    }

    public function test_the_fixture_reaches_every_bucket_and_odd_value(): void
    {
        $this->seedFixture();
        $res = $this->get('/jnt_rts?from=2026-10-01&to=2026-11-30')->assertOk();
        $rows = collect($res->viewData('results'));

        $this->assertGreaterThan(100, $rows->count());
        foreach (['rts_count', 'delivered_count', 'transit_count'] as $k) $this->assertGreaterThan(0, $rows->sum($k), $k);
        // The donuts' RTS count and the MAX RTS% column also see problematic and detained.
        $this->assertGreaterThan(0, $res->viewData('full')['totalRts']);
        $this->assertTrue($rows->contains(fn ($r) => $r['max_rts'] !== 'N/A' && $r['max_rts'] > $r['current_rts']));
        $this->assertTrue($rows->contains(fn ($r) => $r['current_rts'] === 'N/A'));
        $this->assertTrue($rows->contains(fn ($r) => $r['sender'] === '' && $r['item'] === '' && $r['cod'] === ''));
        $this->assertTrue($rows->contains(fn ($r) => $r['quantity'] >= 300));

        // Each bucket alone (its own group).
        $alone = $rows->filter(fn ($r) => str_starts_with($r['sender'], 'Alone '))->keyBy('sender');
        $expect = [
            0 => [1, 0], 1 => [1, 0], 2 => [1, 0], 3 => [0, 0], 4 => [0, 1], 5 => [1, 0], 6 => [0, 1],
            7 => [0, 0], 8 => [0, 0], 9 => [0, 0], 10 => [1, 0], 11 => [0, 1], 12 => [1, 0],
        ];
        foreach ($expect as $i => [$rts, $delivered]) {
            $this->assertSame([$rts, $delivered], [$alone["Alone $i"]['rts_count'], $alone["Alone $i"]['delivered_count']], "Alone $i");
        }
        $this->assertSame(100.0, $alone['Alone 7']['max_rts'], 'problematic counts in MAX RTS%');
        $this->assertSame(100.0, $alone['Alone 8']['max_rts'], 'detained counts in MAX RTS%');
        $this->assertSame('N/A', $alone['Alone 9']['current_rts'], 'NULL status with a reason is in transit');
    }

    public function test_every_range_gives_what_it_gave_before_with_the_covering_index(): void
    {
        $this->assertTrue(Schema::hasColumn('from_jnts', 'rts_flags'), 'the migration adds from_jnts.rts_flags');
        $this->seedFixture();
        $this->assertSameAsBefore();
    }

    public function test_every_range_gives_what_it_gave_before_without_the_column(): void
    {
        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('from_jnts', 'rts_flags'));
        $this->seedFixture();
        $this->assertSameAsBefore();
    }

    public function test_with_the_column_but_not_yet_the_index_it_is_the_same_and_unforced(): void
    {
        DB::statement('DROP INDEX idx_from_jnts_rts_cover');
        $this->seedFixture();
        $this->assertSameAsBefore();

        $sql = implode("\n", $this->queriesOf(fn () => $this->get('/jnt_rts?from=2026-11-01&to=2026-11-30')->assertOk()));
        $this->assertStringContainsString('rts_flags', $sql);
        $this->assertStringNotContainsString('indexed by', $sql);
    }

    public function test_the_page_reads_the_buckets_from_rts_flags_when_it_is_there(): void
    {
        $this->seedFixture();
        $sql = array_values(array_filter(
            $this->queriesOf(fn () => $this->get('/jnt_rts?from=2026-11-01&to=2026-11-30')->assertOk()),
            fn ($q) => str_contains($q, 'from_jnts') && !str_contains($q, 'sqlite_master') && !str_contains($q, 'pragma')
        ));

        // Spec 409: one statement (397: the groups, the donut's totals, the item list; the last two now from the groups).
        $this->assertCount(1, $sql, implode("\n", $sql));
        foreach ($sql as $q) {
            $this->assertStringNotContainsString('status', $q);
            $this->assertStringNotContainsString('rts_reason', $q);
        }
        $this->assertStringContainsString('rts_flags', $sql[0]);
        foreach ($sql as $q) $this->assertStringContainsString('indexed by idx_from_jnts_rts_cover', $q, 'each read goes through the covering index');
    }

    public function test_without_the_column_the_page_uses_its_own_cases(): void
    {
        $this->migration()->down();
        $this->seedFixture();
        $sql = implode("\n", $this->queriesOf(fn () => $this->get('/jnt_rts?from=2026-11-01&to=2026-11-30')->assertOk()));

        $this->assertStringNotContainsString('rts_flags', $sql);
        $this->assertStringNotContainsString('indexed by', $sql);
        $this->assertStringContainsString("LOWER(status) LIKE '%detain%'", $sql);
    }
}
