<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/RouteGuard.php';
require_once __DIR__ . '/GetRouteWalk.php';

/**
 * Spec 381 Guard 1 (S-381.5): every GET route of routes/web.php, called as a Likha CEO and as an Incepxion CEO, with
 * rows of both companies in the database. Every statement on a Catalog company table must carry the viewer's company
 * predicate with the viewer's values bound (RouteGuard). A route needing an id gets the id of a seeded row of the
 * viewer's company (PARAMS). A route that is global by design, or that sqlite can't run, is in route-allow-381.php with
 * its reason; a new route fails here until it passes or is listed.
 *
 * The walk itself (routes, ids, seeded rows) is GetRouteWalk, shared with spec 385's Owner walk.
 */
class EveryGetRouteTest extends JntCompanyTestCase
{
    use GetRouteWalk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->walkSetUp();
    }

    public function test_S_381_5_every_get_route_reads_only_the_viewers_company(): void
    {
        ['routes' => $allow, 'statements' => $byDesign] = require __DIR__ . '/route-allow-381.php';
        $guard = new RouteGuard();
        $bad = $statuses = $unmapped = $notCeo = $errors = [];
        $routes = $this->routes();
        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co);
            foreach ($routes as $uri) {
                if (isset($allow[$uri])) continue;
                $url = $this->url($uri, $co);
                if ($url === null) { $unmapped[$uri] = true; continue; }
                $log = [];
                DB::listen(function ($q) use (&$log) { $log[] = [$q->sql, $q->bindings]; });
                $this->app['db']->connection()->setEventDispatcher($this->app['events']);
                $res = $this->get($url);
                $status = $res->status();
                $listening = $log;
                $this->app['events']->forget(\Illuminate\Database\Events\QueryExecuted::class);
                $statuses[$co][$uri] = $status;
                if ($status === 403) { $notCeo[$uri] = true; continue; }
                if ($status >= 500) { $errors["{$co} {$uri}"] = substr((string) ($res->exception?->getMessage() ?? $status), 0, 300); continue; }
                foreach ($listening as [$sql, $bindings]) {
                    if ($this->byDesign($sql, $bindings, $byDesign)) continue;
                    $v = $guard->check($sql, $bindings, $co);
                    if (!$v['ok']) $bad["{$co} {$uri}: " . preg_replace('/\s+/', ' ', $sql) . ' ' . json_encode($bindings)] = $v['why'];
                }
            }
        }
        $report = $this->report($statuses, $bad, $unmapped, $notCeo, $errors);
        if ($out = getenv('ROUTE_GUARD_OUT')) file_put_contents($out, $report);
        $this->assertSame([], array_keys($unmapped), "routes needing an id with no PARAMS entry:\n" . $report);
        $this->assertSame([], $errors, "routes failing (500):\n" . $report);
        $this->assertSame([], $bad, "statements without the viewer's company predicate:\n" . $report);
    }

    private function report(array $statuses, array $bad, array $unmapped, array $notCeo, array $errors): string
    {
        $count = [];
        foreach ($statuses as $co => $s) foreach ($s as $uri => $st) $count[$co][$st] = ($count[$co][$st] ?? 0) + 1;
        $lines = ['statuses: ' . json_encode($count), 'not CEO-reachable (403): ' . implode(', ', array_keys($notCeo)),
            'unmapped ids: ' . implode(', ', array_keys($unmapped)), '', '500:'];
        foreach ($errors as $k => $e) $lines[] = "  {$k}: {$e}";
        $lines[] = '';
        $lines[] = 'leaks:';
        foreach ($bad as $k => $why) $lines[] = "  {$k}\n      => {$why}";

        return implode("\n", $lines);
    }
}
