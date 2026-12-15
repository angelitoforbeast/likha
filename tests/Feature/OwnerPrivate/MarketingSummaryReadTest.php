<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\SiteReads\Pages\MarketingSummary\MarketingSummaryRead;
use App\Models\User;
use App\Services\OwnerPrivate\OwnerPrivateRead;
use App\Support\Company;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteRead\SiteReadTestCase;

/**
 * Spec 395: the Marketing Summary page reads (GET /api/gateway/site/reads/page/{key}) on the spec 326 dataset
 * (SummaryDaysTestCase: six pages, 30 days, clock 2026-11-29 10:00 Manila), signed by the read tests' own signer.
 *
 * S-395.1 every key answers exactly what the page's own endpoint (or view) gives the same person for the same filters;
 * S-395.2 who may read (the menu's rule, then the page's own role check), the signed site user, the team scope;
 * S-395.3 the row cap and the time limit.
 */
class MarketingSummaryReadTest extends SummaryDaysTestCase
{
    private const SECRET = 'test-root-secret';
    private const HOST = 'https://likhaaitech.com';
    private const R30 = ['start_date' => self::START, 'end_date' => self::END];
    private const R14 = ['start_date' => '2026-11-15', 'end_date' => self::END];
    private const R7 = ['start_date' => '2026-11-22', 'end_date' => self::END];

    private int $nonce = 0;
    /** @var array<string, User> */
    protected array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php',
            'database/migrations/2026_11_27_100000_add_nav_sections_and_pins.php',
        ]]);
        config([
            'app.url' => self::HOST,
            'services.gateway.url' => 'https://gateway.test', 'services.forbeast_site.key' => 'fbs_test', 'services.forbeast_site.secret' => self::SECRET,
        ]);
        DB::table('app_settings')->insert(['key' => 'site_read.actors', 'value' => 'forbeast:42', 'created_at' => now(), 'updated_at' => now()]);
        $this->seedDataset();
        foreach (['CEO', 'Marketing - OIC', 'Marketing', 'Sales'] as $role) {
            $this->people[$role] = $this->user($role, strtolower(str_replace([' ', '-'], '', $role)) . '-read@example.test');
        }
        Auth::forgetGuards();
    }

    protected function tearDown(): void
    {
        MarketingSummaryRead::$clock = null;
        parent::tearDown();
    }

    // ---- the signed read ----

    protected function pageRead(string $key, array $query, ?User $as = null, array $o = []): TestResponse
    {
        if ($as !== null && !array_key_exists('site_user', $query)) $query['site_user'] = (string) $as->id;
        $raw = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $path = '/api/gateway/site/reads/page/' . $key;
        $ts = (string) now()->getTimestamp();
        $nonce = md5('n' . (++$this->nonce) . $this->name());
        $headers = ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => $o['actor'] ?? '42',
            'X-Site-Read-Signature' => 'v1=' . SiteReadTestCase::signature(self::SECRET, $path, $raw, $ts, $nonce, $o['actor'] ?? '42')];
        $request = Request::create(self::HOST . $path . ($raw === '' ? '' : '?' . $raw), 'GET');
        foreach ($headers as $n => $v) $request->headers->set($n, $v);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->assertFalse(Auth::guard()->hasUser(), 'the read leaves no signed-in user behind');

        return TestResponse::fromBaseResponse($response, $request);
    }

    /** The contract's answer: {key, built_at, data, meta} (spec 398: the 393 envelope, at the top level). */
    private function ok(TestResponse $r, string $key, int $status = 200): array
    {
        $this->assertSame($status, $r->getStatusCode(), $r->getContent());
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($j));
        $this->assertSame($key, $j['key']);
        $this->assertSame('2026-11-29T10:00:00+08:00', $j['built_at']);

        return $j;
    }

    private function refused(TestResponse $r, int $status, string $code): void
    {
        $this->assertSame($status, $r->getStatusCode(), $r->getContent());
        $this->assertSame(['v' => 1, 'error' => $code], json_decode($r->getContent(), true));
    }

    /** The page's own JSON endpoint for $who (its second call, so both answers come from the same warm cache). */
    private function web(User $who, string $path, array $query): array
    {
        $this->actingAs($who)->getJson($path . '?' . http_build_query($query));
        $j = $this->actingAs($who)->getJson($path . '?' . http_build_query($query))->json();
        Auth::forgetGuards();

        return $j;
    }

    /** The page's values as the 393 envelope writes them (spec 398: a float keeps its .0). */
    private function asJson(mixed $v): mixed
    {
        return json_decode(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), true);
    }

    // ---- S-395.1 ----

    public function test_S_395_1_marketing_summary_is_the_pages_item_summary(): void
    {
        foreach ([['CEO', self::R30], ['Marketing', self::R30], ['Marketing - OIC', ['start_date' => '2026-11-22', 'end_date' => self::END]],
            ['CEO', self::R30 + ['partial_date' => self::TODAY]], ['CEO', self::R30 + ['view_as' => 'marketing']], ['CEO', ['start_date' => self::END, 'end_date' => self::END]]] as [$role, $q]) {
            $who = $this->people[$role];
            $page = $this->web($who, '/owner/private/item-summary', $q + ['async' => 1, 'for' => 'owner_private']);
            $data = $this->ok($this->pageRead('marketing-summary', $q, $who), 'marketing-summary');
            $this->assertSame('hit', $page['_cache']);
            $this->assertSame($page, $data['data'], $role . ' ' . json_encode($q));
            $this->assertSame(['rows' => count($page['rows']), 'capped' => false], $data['meta']);
            $this->assertNotEmpty($page['rows']);
        }
    }

    public function test_S_395_1_marketing_summary_answers_calculating_as_the_page_does(): void
    {
        config(['owner_private.inline_seconds' => 0]);
        $who = $this->people['CEO'];
        $data = $this->ok($this->pageRead('marketing-summary', self::R30, $who), 'marketing-summary', 202);
        $this->assertSame('calculating', $data['data']['status']);
        $this->assertSame([self::START, self::END], [$data['data']['start_date'], $data['data']['end_date']]);
        $this->assertSame(['rows' => 0, 'capped' => false], $data['meta']);
    }

    public function test_S_395_1_columns_are_what_the_page_is_built_from(): void
    {
        foreach ([['CEO', []], ['CEO', ['view_as' => 'marketing']], ['Marketing', []], ['Marketing - OIC', []]] as [$role, $q]) {
            $who = $this->people[$role];
            $view = $this->actingAs($who)->get('/owner/private' . ($q ? '?' . http_build_query($q) : ''));
            Auth::forgetGuards();
            $data = $this->ok($this->pageRead('marketing-summary-columns', $q, $who), 'marketing-summary-columns')['data'];
            $this->assertSame($this->asJson($view->viewData('ownerPrivateColsConfig')), $data['config'], $role);
            $this->assertSame($this->asJson((object) $view->viewData('colFormatRules')), $data['formats'] === [] ? [] : $data['formats']);
            $this->assertEquals($view->viewData('breakevenTargetPct'), $data['breakeven_pct']);
            $this->assertEquals([$view->viewData('feeShipping'), $view->viewData('feeCodRate'), $view->viewData('feeVatRate')], array_values($data['fees']));
            $this->assertSame([(bool) $view->viewData('isCEO'), $view->viewData('viewAs'), (bool) $view->viewData('effectiveIsCEO')], [$data['is_ceo'], $data['view_as'], $data['effective_is_ceo']]);
            $this->assertSame($this->asJson(\App\Support\OwnerPrivateColumns::forPage((bool) $view->viewData('effectiveIsCEO'), null, (bool) $view->viewData('claudeActionText'))), $data['columns']);
            // The page's column list in its source is the same list.
            $this->assertStringContainsString(\App\Support\OwnerPrivateColumns::jsList((bool) $view->viewData('effectiveIsCEO'), null, '          ', (bool) $view->viewData('claudeActionText')), $view->getContent());
        }
    }

    public function test_S_395_1_page_breakdown_is_the_pages_range_breakdown(): void
    {
        foreach ([['CEO', 'pahina alpha', self::R30], ['Marketing', 'pahina gamma', self::R30], ['CEO', 'pahina beta', ['start_date' => '2026-11-22', 'end_date' => self::END]]] as [$role, $key, $q]) {
            $who = $this->people[$role];
            $page = $this->web($who, '/owner/private/page-range-breakdown', $q + ['page_key' => $key]);
            $data = $this->ok($this->pageRead('marketing-summary-page', $q + ['page_key' => $key], $who), 'marketing-summary-page');
            $this->assertSame($page, $data['data']);
            $this->assertSame(count($page['rows']), $data['meta']['rows']);
        }
    }

    public function test_S_395_1_breakdown_is_the_matrix_views_data(): void
    {
        foreach ([['CEO', self::R14], ['Marketing', ['start_date' => '2026-11-22', 'end_date' => self::END, 'item' => '1 x Zorblat Lamp']]] as [$role, $q]) {
            $who = $this->people[$role];
            $webQ = $q;
            if (isset($webQ['item'])) {
                $webQ['items'] = [$webQ['item']];
                unset($webQ['item']);
            }
            $view = $this->actingAs($who)->get('/owner/private/breakdown?' . http_build_query($webQ))->assertOk();
            Auth::forgetGuards();
            $data = $this->ok($this->pageRead('marketing-summary-breakdown', $q, $who), 'marketing-summary-breakdown');
            foreach (['startDate', 'endDate', 'dates', 'pages', 'allItems', 'selectedItems', 'isCeoView'] as $k) {
                $this->assertSame($this->asJson($view->viewData($k)), $data['data'][$k], $k);
            }
            $this->assertSame(count($view->viewData('pages')), $data['meta']['rows']);
        }
    }

    public function test_S_395_1_edit_logs_are_the_log_views_rows(): void
    {
        $this->saveRts();
        $this->saveCogs();
        Auth::forgetGuards();
        foreach ([['CEO', []], ['Marketing - OIC', ['item' => 'Lamp']], ['CEO', ['page' => 'Pahina Alpha', 'scope' => 'rts', 'changed_only' => '1']]] as [$role, $q]) {
            $who = $this->people[$role];
            $view = $this->actingAs($who)->get('/owner/private/edit-logs?' . http_build_query($q))->assertOk();
            Auth::forgetGuards();
            $data = $this->ok($this->pageRead('marketing-summary-edit-logs', $q, $who), 'marketing-summary-edit-logs')['data'];
            $rows = array_map(fn ($r) => (array) $r, $view->viewData('rows')->items());
            if (!$view->viewData('isCeoView')) $rows = array_map(fn ($r) => array_diff_key($r, ['old_item_value_ceo' => 1, 'new_item_value_ceo' => 1]), $rows);
            $this->assertSame($this->asJson($rows), $data['rows'], $role);
            $this->assertNotEmpty($data['rows']);
            $this->assertSame([$view->viewData('rows')->total(), $view->viewData('isCeoView')], [$data['total'], $data['isCeoView']]);
            $this->assertSame($this->asJson($view->viewData('allPages')->all()), $data['all_pages']);
            if ($role !== 'CEO') $this->assertArrayNotHasKey('new_item_value_ceo', $data['rows'][0]);
        }
    }

    /**
     * daily/data stops on sqlite (MySQL temporary tables), so here the key runs the page's own statements: the same SQL
     * and bindings as the page, and it answers `unavailable` where the page fails (daily/data's error text, with the SQL
     * in it, is never passed on). Its whole answer is compared on MySQL in the result; its success path is below.
     */
    public function test_S_395_1_daily_runs_the_pages_statements_and_never_passes_its_error_on(): void
    {
        $ceo = $this->people['CEO'];
        $q = ['start_date' => '2026-11-22', 'end_date' => self::END];
        // /owner/private/data is not a key: the page's script never calls it, and it builds a temporary table from a
        // SELECT over the live order tables that no time limit can stop (see the result).
        $this->refused($this->pageRead('marketing-summary-data', $q, $ceo), 404, 'not_found');
        foreach ([['marketing-summary-daily', '/owner/private/daily/data', $q]] as [$key, $path, $query]) {
            $sql = function (\Closure $run) {
                \Illuminate\Support\Facades\Cache::flush();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $run();
                DB::disableQueryLog();
                $keep = fn ($l) => !preg_match('/pragma_table_xinfo|sqlite_master|app_settings|nav_link|users|employee_profiles|SESSION|page_settings|select \* from "cache/i', $l['query']);

                return array_values(array_map(fn ($l) => [$l['query'], $l['bindings']], array_filter(DB::getQueryLog(), $keep)));
            };
            $webSql = $sql(function () use ($ceo, $path, $query) {
                $this->actingAs($ceo)->getJson($path . '?' . http_build_query($query));
                Auth::forgetGuards();
            });
            $readSql = $sql(fn () => $this->refused($this->pageRead($key, $query, $ceo), 503, 'unavailable'));
            $this->assertNotEmpty($webSql);
            $this->assertSame($webSql, $readSql, $key);
        }
    }

    public function test_S_395_1_daily_passes_the_pages_answer_on_with_its_row_cap(): void
    {
        $answer = ['rows' => [['date' => '2026-11-27', 'orders' => 10], ['date' => '2026-11-28', 'orders' => 12]], 'totals' => ['orders' => 22]];
        $this->app->instance(OwnerPrivateRead::class, new class($answer) extends OwnerPrivateRead
        {
            public function __construct(private array $answer) {}

            public function dailyData(\Illuminate\Http\Request $request)
            {
                $this->checkCEOAccess();

                return response()->json($this->answer + ['asked' => $request->query()]);
            }
        });
        $data = $this->ok($this->pageRead('marketing-summary-daily', ['start_date' => '2026-11-27', 'end_date' => self::END], $this->people['CEO']), 'marketing-summary-daily');
        $this->assertSame($answer['rows'], $data['data']['rows']);
        $this->assertSame($answer['totals'], $data['data']['totals']);
        $this->assertSame(['start_date' => '2026-11-27', 'end_date' => self::END], $data['data']['asked']);
        $this->assertSame(['rows' => 2, 'capped' => false], $data['meta']);
        $this->refused($this->pageRead('marketing-summary-daily', self::R7, $this->people['Marketing']), 403, 'actor');
    }

    public function test_S_395_3_the_breakdown_reads_up_to_14_days(): void
    {
        $this->ok($this->pageRead('marketing-summary-breakdown', self::R14, $this->people['CEO']), 'marketing-summary-breakdown');
        $this->refused($this->pageRead('marketing-summary-breakdown', ['start_date' => '2026-11-14', 'end_date' => self::END], $this->people['CEO']), 422, 'filters');
    }

    // ---- S-395.2 ----

    public function test_S_395_2_only_the_roles_the_menu_shows_and_the_page_serves_read(): void
    {
        $keys = ['marketing-summary' => self::R30, 'marketing-summary-columns' => [], 'marketing-summary-page' => self::R30 + ['page_key' => 'pahina alpha'],
            'marketing-summary-breakdown' => self::R14, 'marketing-summary-edit-logs' => [], 'marketing-summary-daily' => self::R7];
        foreach ($keys as $key => $q) {
            // A role the menu doesn't show the page to.
            $this->refused($this->pageRead($key, $q, $this->people['Sales']), 403, 'actor');
        }
        // The menu shows it to Marketing, but the page itself serves Daily to the CEO only, and the edit logs to the CEO and
        // Marketing - OIC: the read never shows a role more than the page does.
        $this->refused($this->pageRead('marketing-summary-daily', self::R7, $this->people['Marketing']), 403, 'actor');
        $this->refused($this->pageRead('marketing-summary-daily', self::R7, $this->people['Marketing - OIC']), 403, 'actor');
        $this->refused($this->pageRead('marketing-summary-edit-logs', [], $this->people['Marketing']), 403, 'actor');
        $this->ok($this->pageRead('marketing-summary-edit-logs', [], $this->people['Marketing - OIC']), 'marketing-summary-edit-logs');

        // The CEO unticks Marketing Summary for Marketing in nav-settings: Marketing reads nothing, though the page's own
        // check would let them in.
        $link = DB::table('nav_links')->where('route_url', '/owner/private')->value('id');
        DB::table('nav_link_role_visibility')->where('nav_link_id', $link)->where('role', 'Marketing')->update(['is_visible' => false]);
        $this->refused($this->pageRead('marketing-summary', self::R30, $this->people['Marketing']), 403, 'actor');
        $this->ok($this->pageRead('marketing-summary-columns', [], $this->people['CEO']), 'marketing-summary-columns');
        // Ticking it for Sales opens the menu's rule, but the page's own check still refuses Sales.
        DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $link, 'role' => 'Sales', 'is_visible' => true]);
        $this->refused($this->pageRead('marketing-summary', self::R30, $this->people['Sales']), 403, 'actor');
    }

    public function test_S_395_2_the_signed_site_user_and_the_parameters(): void
    {
        $ceo = $this->people['CEO'];
        // No site user, a malformed one, someone unknown, a deactivated person.
        $this->refused($this->pageRead('marketing-summary', self::R30), 422, 'filters');
        foreach (['0', '01', 'x'] as $bad) $this->refused($this->pageRead('marketing-summary', self::R30 + ['site_user' => $bad]), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary', self::R30 + ['site_user' => '99999']), 403, 'actor');
        DB::table('employee_profiles')->where('user_id', $this->people['Marketing']->id)->update(['status' => 'Inactive']);
        $this->refused($this->pageRead('marketing-summary', self::R30, $this->people['Marketing']), 403, 'actor');
        // An unknown key; parameters that aren't the key's, or don't pass its rules; a range over 92 days.
        $this->refused($this->pageRead('marketing-summary-nope', self::R30, $ceo), 404, 'not_found');
        $this->refused($this->pageRead('marketing-summary', self::R30 + ['refresh' => '1'], $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary', ['start_date' => self::END, 'end_date' => self::START], $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary', ['start_date' => '2026-11-31', 'end_date' => self::END], $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary', ['start_date' => '2026-08-01', 'end_date' => self::END], $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary', self::R30 + ['view_as' => 'owner'], $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary-page', self::R30, $ceo), 422, 'filters');
        $this->refused($this->pageRead('marketing-summary-columns', ['_team_pages' => 'x'], $ceo), 422, 'filters');
        // A "*" actor reads only with a Page list, which a page read never has.
        DB::table('app_settings')->where('key', 'site_read.actors')->update(['value' => 'forbeast:*']);
        $this->refused($this->pageRead('marketing-summary', self::R30, $ceo, ['actor' => '77']), 403, 'actor');
    }

    public function test_S_395_2_a_person_in_a_team_reads_only_their_teams_pages(): void
    {
        $lead = $this->people['Marketing - OIC'];
        $staff = $this->people['Marketing'];
        foreach (['Pahina Alpha' => '1001', 'Pahina Beta' => '1002', 'Pahina Gamma' => '1003', 'Pahina Delta' => '1004', 'Pahina Epsilon' => '1005', 'Pahina Zeta' => '1006'] as $name => $id) {
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id, 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('app_settings')->insert(['key' => 'site_identity.enabled', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        $chart = ['v' => 1, 'boxes' => [
            ['id' => 'aaaaaaaaaaa0', 'title' => 'CEO', 'parent_id' => null, 'user_id' => $this->people['CEO']->id],
            ['id' => 'aaaaaaaaaaa1', 'title' => 'Team A', 'parent_id' => 'aaaaaaaaaaa0', 'user_id' => $lead->id],
            ['id' => 'aaaaaaaaaaa2', 'title' => 'Staff', 'parent_id' => 'aaaaaaaaaaa1', 'user_id' => $staff->id],
        ], 'adds' => [], 'org' => OrgChart::defaultOrg()];
        $chart['org']['boxes'] = ['aaaaaaaaaaa1' => ['level' => 'team-leader', 'team' => ['name' => 'A', 'pages' => ['Pahina Alpha', 'Pahina Beta']]]];
        $co = Company::current();
        DB::table('app_settings')->insert(['key' => OrgChartStore::chartKey($co), 'value' => json_encode($chart), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('app_settings')->insert(['key' => OrgChartStore::versionKey($co), 'value' => '3', 'created_at' => now(), 'updated_at' => now()]);

        $rows = $this->ok($this->pageRead('marketing-summary', self::R30, $staff), 'marketing-summary')['data']['rows'];
        $this->assertSame(['pahina alpha', 'pahina beta'], array_column($rows, 'page_key'));
        $all = $this->ok($this->pageRead('marketing-summary', self::R30, $this->people['CEO']), 'marketing-summary')['data']['rows'];
        $this->assertGreaterThan(2, count($all), 'the CEO: every page');
        $this->assertSame(array_values(array_filter($all, fn ($r) => in_array($r['page_key'], ['pahina alpha', 'pahina beta'], true)))[0]['adspent'], $rows[0]['adspent']);

        $this->ok($this->pageRead('marketing-summary-page', self::R30 + ['page_key' => 'pahina beta'], $staff), 'marketing-summary-page');
        $this->refused($this->pageRead('marketing-summary-page', self::R30 + ['page_key' => 'pahina gamma'], $staff), 403, 'actor');
        $matrix = $this->ok($this->pageRead('marketing-summary-breakdown', self::R14, $lead), 'marketing-summary-breakdown')['data'];
        $this->assertSame(['pahina alpha', 'pahina beta'], array_column($matrix['pages'], 'page_key'));
        // The item list is the team's pages' items only (Gamma's bottle is not theirs); the CEO's has it.
        $this->assertSame(['1 x Zorblat Lamp', '2 x Quillex Fan'], $matrix['allItems']);
        $this->assertContains('1 x Mirro Bottle', $this->ok($this->pageRead('marketing-summary-breakdown', self::R14, $this->people['CEO']), 'marketing-summary-breakdown')['data']['allItems']);

        // The edit logs of the team's pages only, before paging: rows, total, users and pages. A team member's filter on
        // another team's page reads nothing.
        $this->saveRts();
        $this->saveCogs();
        Auth::forgetGuards();
        DB::table('page_item_settings_log')->insert(['user_email' => 'other@example.test', 'action' => 'rts', 'page_name' => 'Pahina Gamma',
            'item_name' => '1 x Mirro Bottle', 'effective_date' => '2026-11-20', 'old_rts_pct' => 18, 'new_rts_pct' => 19, 'created_at' => now(), 'updated_at' => now()]);
        $ceoLogs = $this->ok($this->pageRead('marketing-summary-edit-logs', [], $this->people['CEO']), 'marketing-summary-edit-logs')['data'];
        $teamLogs = $this->ok($this->pageRead('marketing-summary-edit-logs', [], $lead), 'marketing-summary-edit-logs')['data'];
        $this->assertContains('Pahina Gamma', array_column($ceoLogs['rows'], 'page_name'));
        $this->assertSame($ceoLogs['total'] - 1, $teamLogs['total']);
        $this->assertNotContains('Pahina Gamma', array_column($teamLogs['rows'], 'page_name'));
        $this->assertNotContains('Pahina Gamma', $teamLogs['all_pages']);
        $this->assertNotContains('other@example.test', $teamLogs['all_users']);
        $this->assertContains('other@example.test', $ceoLogs['all_users']);
        $this->assertSame(0, $this->ok($this->pageRead('marketing-summary-edit-logs', ['page' => 'Pahina Gamma'], $lead), 'marketing-summary-edit-logs')['data']['total']);

        // The Daily Summary is the company's: never for someone the teams narrow (the page serves the CEO only anyway).
        $this->refused($this->pageRead('marketing-summary-daily', self::R7, $staff), 403, 'actor');        // The page filter list keeps the ad rows' own spellings (as the page's), only the team's.
        $this->assertSame(['Pahina Alpha', 'Pahina Beta', 'pahina alpha'], $this->ok($this->pageRead('marketing-summary-columns', [], $staff), 'marketing-summary-columns')['data']['pages']);
    }

    public function test_S_395_2_the_signature_names_the_key(): void
    {
        // Signed for one key, sent to another: the guard's 401, nothing read.
        $who = $this->people['CEO'];
        $raw = 'site_user=' . $who->id;
        $ts = (string) now()->getTimestamp();
        $nonce = md5('swap' . $this->name());
        $request = Request::create(self::HOST . '/api/gateway/site/reads/page/marketing-summary-columns?' . $raw, 'GET');
        foreach (['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce, 'X-Site-Read-Actor' => '42',
            'X-Site-Read-Signature' => 'v1=' . SiteReadTestCase::signature(self::SECRET, '/api/gateway/site/reads/page/marketing-summary', $raw, $ts, $nonce, '42')] as $n => $v) {
            $request->headers->set($n, $v);
        }
        $this->refused(TestResponse::fromBaseResponse($this->app->make(HttpKernel::class)->handle($request), $request), 401, 'refused');
        // A key that can't be one never reaches the guard's read (the route has no match).
        $this->assertSame(404, $this->pageRead('Marketing_Summary', [], $who)->getStatusCode());
    }

    // ---- S-395.3 ----

    public function test_S_395_3_the_row_cap_cuts_the_list_and_says_so(): void
    {
        config(['site_page_reads.marketing-summary-test' => CappedItems::class]);
        $data = $this->ok($this->pageRead('marketing-summary-test', self::R30, $this->people['CEO']), 'marketing-summary-test');
        $this->assertSame(['rows' => 2, 'capped' => true], $data['meta']);
        $this->assertCount(2, $data['data']['rows']);
    }

    public function test_S_395_3_a_read_over_its_time_limit_is_refused_never_sent(): void
    {
        $t = 0.0;
        MarketingSummaryRead::$clock = function () use (&$t) {
            $t += 7000.0; // every look at the clock: 7 s later

            return $t;
        };
        // marketing-summary's limit is 12 s: a read that took 7 s passes, the columns' 4 s limit doesn't.
        $this->ok($this->pageRead('marketing-summary', self::R30, $this->people['CEO']), 'marketing-summary');
        $this->refused($this->pageRead('marketing-summary-columns', [], $this->people['CEO']), 503, 'too_slow');
    }

    public function test_S_395_3_every_key_has_its_own_limit_and_cap_within_the_contract(): void
    {
        // Spec 398: the registry holds every section's keys; these are the Marketing Summary's.
        foreach (array_filter(config('site_page_reads'), fn ($k) => str_starts_with($k, 'marketing-summary'), ARRAY_FILTER_USE_KEY) as $key => $class) {
            $read = app($class);
            $this->assertNotNull($read, $key);
            $this->assertSame('/owner/private', $read->navPath());
            $this->assertTrue(defined($class . '::LIMIT_MS'), $key);
            $this->assertLessThanOrEqual(15000, $class::LIMIT_MS, $key);
            $this->assertTrue(defined($class . '::ROWS'), $key);
        }
    }

    public function test_the_page_answers_with_the_same_service_the_read_uses(): void
    {
        $this->assertInstanceOf(OwnerPrivateRead::class, app(OwnerPrivateRead::class));
        $src = file_get_contents(app_path('Http/Controllers/OwnerPrivateController.php'));
        foreach (['index', 'data', 'itemSummary', 'editLogs', 'breakdownPage', 'pageRangeBreakdown', 'daily', 'dailyData'] as $m) {
            $this->assertMatchesRegularExpression('/return \$this->read\(\)->' . $m . '\(/', $src, $m);
        }
    }
}

/** A marketing-summary read with a cap of 2 rows (S-395.3). */
final class CappedItems extends \App\Services\SiteReads\Pages\MarketingSummary\MarketingSummaryRead
{
    public const ROW_CAP = 2;
    public const ROWS = 'rows';

    public function key(): string
    {
        return 'marketing-summary-test';
    }

    public function rules(): array
    {
        return (new \App\Services\SiteReads\Pages\MarketingSummary\Items())->rules();
    }

    public function read(array $params, User $siteUser): array
    {
        return (new \App\Services\SiteReads\Pages\MarketingSummary\Items())->read($params, $siteUser);
    }
}
