<?php

namespace Tests\Feature\Owner385;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\S381\GetRouteWalk;
use Tests\Feature\Company\S381\RouteGuard;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/../Company/381/RouteGuard.php';
require_once __DIR__ . '/../Company/381/GetRouteWalk.php';

/**
 * Spec 385 A.1 and B.4: every GET route of routes/web.php (the web group), walked by a CEO and by an Owner of the same
 * company, for both companies, on the seeded rows of spec 381's route walk (GetRouteWalk: rows of both companies, an id
 * of the viewer's company for each route that needs one). The Owner gets the status the CEO gets on every route: 200
 * where the CEO gets 200, 403 or 404 where the CEO does. And every statement the Owner's requests run on a company table
 * carries the Owner's company (RouteGuard, as for the CEO in S-381.5), so an Owner of one company reads nothing of the
 * other. The routes and statements spec 381 leaves out (route-allow-381.php) are left out here too.
 *
 * With SPEC385_PRINT=1 the status counts are printed (the numbers in the result).
 */
class OwnerRouteWalkTest extends JntCompanyTestCase
{
    use GetRouteWalk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->walkSetUp();
    }

    public function test_S_385_A_1_an_owner_gets_the_status_a_ceo_of_the_same_company_gets_on_every_get_route(): void
    {
        ['routes' => $allow] = require __DIR__ . '/../Company/381/route-allow-381.php';
        $routes = array_values(array_filter($this->routes(), fn ($uri) => !isset($allow[$uri])));
        $diff = $errors = $count = [];
        foreach (['likha', 'incepxion'] as $co) {
            $ceo = $this->walk($co, 'CEO', $routes);
            $owner = $this->walk($co, 'Owner', $routes);
            foreach ($routes as $uri) {
                $c = $ceo[$uri] ?? 'unmapped';
                $o = $owner[$uri] ?? 'unmapped';
                $count[$co]['CEO'][$c] = ($count[$co]['CEO'][$c] ?? 0) + 1;
                $count[$co]['Owner'][$o] = ($count[$co]['Owner'][$o] ?? 0) + 1;
                if ($c !== $o) $diff[] = "{$co} {$uri}: CEO {$c}, Owner {$o}";
                if (is_int($o) && $o >= 500) $errors[] = "{$co} {$uri}: Owner {$o}";
            }
        }
        if (getenv('SPEC385_PRINT')) fwrite(STDERR, "\nS-385.A.1 statuses (" . count($routes) . " routes): " . json_encode($count) . "\n");
        $this->assertSame([], $diff, "routes where the Owner's status differs from the CEO's:\n" . implode("\n", $diff));
        $this->assertSame([], $errors);
        foreach (['likha', 'incepxion'] as $co) {
            $this->assertGreaterThan(200, $count[$co]['Owner'][200] ?? 0, "the walk opened most pages for {$co}'s Owner");
        }
    }

    public function test_S_385_B_4_every_statement_of_an_owners_pages_reads_only_the_owners_company(): void
    {
        ['routes' => $allow, 'statements' => $byDesign] = require __DIR__ . '/../Company/381/route-allow-381.php';
        $guard = new RouteGuard();
        $bad = [];
        foreach (['likha', 'incepxion'] as $co) {
            $this->signIn($co, 'Owner');
            foreach ($this->routes() as $uri) {
                if (isset($allow[$uri])) continue;
                $url = $this->url($uri, $co);
                if ($url === null) continue;
                $log = [];
                DB::listen(function ($q) use (&$log) { $log[] = [$q->sql, $q->bindings]; });
                $res = $this->quietGet($url);
                $this->app['events']->forget(\Illuminate\Database\Events\QueryExecuted::class);
                if ($res->status() >= 400) continue;
                foreach ($log as [$sql, $bindings]) {
                    if ($this->byDesign($sql, $bindings, $byDesign)) continue;
                    $v = $guard->check($sql, $bindings, $co);
                    if (!$v['ok']) $bad["{$co} {$uri}: " . preg_replace('/\s+/', ' ', $sql) . ' ' . json_encode($bindings)] = $v['why'];
                }
            }
        }
        $this->assertSame([], $bad, "statements of an Owner's pages without the Owner's company:\n" . print_r($bad, true));
    }

    /** @return array<string, int> route => status, for a new $role user of $co walking $routes */
    private function walk(string $co, string $role, array $routes): array
    {
        $this->signIn($co, $role);
        $out = [];
        foreach ($routes as $uri) {
            $url = $this->url($uri, $co);
            if ($url === null) continue;
            $out[$uri] = $this->quietGet($url)->status();
        }

        return $out;
    }

    /** A GET whose page writes straight to the output (/phpinfo) leaves nothing in the test run's output. */
    private function quietGet(string $url): \Illuminate\Testing\TestResponse
    {
        ob_start();
        try {
            return $this->get($url);
        } finally {
            ob_end_clean();
        }
    }
}
