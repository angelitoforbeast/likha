<?php

namespace Tests\Feature\OwnerPrivate;

use App\Http\Controllers\OwnerColumnSettingsController;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Spec 339, S-339.2 to S-339.4: what each role gets of Claude Action, on spec 326's dataset (its per-day caches, an
 * excluded page and a page without rows). Every note text holds the marker, so one search of a body finds a leak.
 */
class ClaudeActionRolesTest extends SummaryDaysTestCase
{
    use RunsColumnSettingsScript;

    private const M     = 'ZX339';
    private const OIC   = 'Marketing - OIC';
    private const TEAM  = [self::OIC, 'Marketing Staff 1'];
    private const RANGE = 'start_date=2026-11-25&end_date=' . self::END;
    private const SUMMARY   = '/owner/private/item-summary?' . self::RANGE;
    private const FOR_PAGE  = self::SUMMARY . '&for=owner_private';
    private const DAYS      = '/owner/private/page-range-breakdown?page_key=pahina+alpha&' . self::RANGE;
    private const BREAKDOWN = '/owner/private/breakdown?page_key=pahina+alpha&' . self::RANGE;
    private const ALPHA = self::M . "-action-alpha <script>alert('x')</script> <b>taasan</b> ang badyet, huwag muna itigil 🚀 ñ \"q\"";

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        if (!Schema::hasTable('tasks')) {
            Schema::create('tasks', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('status')->nullable();
                $t->timestamps();
            });
        }
        // Read by the ad-delivery answer only (amendment 2: it must answer 200 here, or it proves nothing).
        Schema::table('macro_output', fn (Blueprint $t) => $t->string('botcake_ad_id', 64)->nullable());
        Schema::table('ads_manager_reports', function (Blueprint $t) {
            foreach (['campaign_id', 'campaign_name', 'ad_set_id', 'ad_id'] as $column) $t->string($column)->nullable();
        });
        $this->seedDataset();

        $this->note('pahina alpha', self::END, self::ALPHA);
        $this->note('pahina alpha', '2026-11-27', self::M . '-action-day-before');
        $this->note('pahina beta', self::END, self::M . '-action-long ' . str_repeat('mahaba ', 270));
        $this->note('pahina gamma', self::END, null);                 // a reason only
        $this->note('pahina epsilon', self::END, self::M . '-action-excluded');
        $this->note('pahina zeta', self::END, self::M . '-action-no-row');
        $this->note('another team page', self::END, self::M . '-action-other-team');
        foreach (['pahina alpha', 'pahina epsilon'] as $page) {
            DB::table('page_day_ceo_actions')->insert(['page_key' => $page, 'ts_date' => self::END, 'action' => self::M . '-ceo-action',
                'reason' => self::M . '-ceo-reason', 'source' => self::M . '-ceo-source', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function note(string $page, string $day, ?string $action): void
    {
        DB::table('page_day_claude_actions')->insert(['page_key' => $page, 'ts_date' => $day, 'action' => $action,
            'reason' => self::M . '-reason', 'source' => self::M . '-source', 'created_at' => '2026-11-28 08:00:00', 'updated_at' => '2026-11-28 09:31:00']);
    }

    private function as(string $role): static
    {
        auth()->forgetGuards();
        $email = 'r' . md5($role) . '@example.test';
        $this->actingAs(User::where('email', $email)->first() ?? $this->user($role, $email));

        return $this;
    }

    /** The CEO ticks exactly these roles, through the real save. */
    private function tick(string ...$roles): void
    {
        $lists = [];
        foreach (self::TEAM as $r) $lists[$r] = in_array($r, $roles, true) ? ['orders', 'action', 'claude_action'] : ['orders', 'action'];
        $this->as('CEO')->postJson('/owner/column-settings/save', ['table' => 'owner_private', 'visible_by_role' => $lists])->assertOk();
    }

    /** A page without what differs per request (the CSRF token). */
    private function page(string $role, string $url): string
    {
        $html = $this->as($role)->get($url)->assertOk()->getContent();

        return str_replace((string) csrf_token(), 'CSRF', $html);
    }

    /** @return array<string, array> rows by page key */
    private function rows(TestResponse $res): array
    {
        $rows = collect($res->assertOk()->json('rows'))->keyBy('page_key')->all();
        foreach (['pahina alpha', 'pahina beta', 'pahina gamma', 'pahina delta'] as $k) $this->assertArrayHasKey($k, $rows);

        return $rows;
    }

    private function assertNoText(string $body, string $msg): void
    {
        $this->assertFalse(str_contains($body, self::M), "{$msg}: a note text is in the answer");
    }

    /** @return array<string, array{0: string}> */
    public static function team(): array
    {
        return [self::OIC => [self::OIC], 'Marketing Staff 1' => ['Marketing Staff 1']];
    }

    private static function other(string $role): string
    {
        return $role === 'Marketing Staff 1' ? self::OIC : 'Marketing Staff 1';
    }

    // ── S-339.2 See ──────────────────────────────────────────────────────

    #[DataProvider('team')]
    public function test_S_339_2_1_a_ticked_role_gets_only_the_action_text_of_its_own_rows(string $role): void
    {
        $before = self::normal($this->as($role)->getJson(self::FOR_PAGE)->assertOk()->json());
        $this->tick($role);

        $res  = $this->as($role)->getJson(self::FOR_PAGE);
        $rows = $this->rows($res);
        $this->assertSame(self::ALPHA, $rows['pahina alpha']['claude_action']);
        $this->assertSame(trim(self::M . '-action-long ' . str_repeat('mahaba ', 270)), $rows['pahina beta']['claude_action']);
        $this->assertNull($rows['pahina gamma']['claude_action']);   // the note has only a reason
        $this->assertNull($rows['pahina delta']['claude_action']);   // no note

        foreach (['-reason', '-source', '-ceo-', '-action-excluded', '-action-no-row', '-action-other-team', '-action-day-before'] as $s) {
            $this->assertFalse(str_contains($res->getContent(), self::M . $s), "{$role}: {$s}");
        }
        foreach ($rows as $k => $row) {
            foreach (['claude_reason', 'claude_at', 'claude_source', 'ceo_action', 'ceo_reason', 'ceo_at', 'ceo_source'] as $f) {
                $this->assertArrayHasKey($f, $row);
                $this->assertNull($row[$f], "{$k} {$f}");
            }
        }
        $this->assertStringContainsString('application/json', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('private', $res->headers->get('Cache-Control'));

        // Nothing else in the answer differs from the one without the tick.
        $after = self::normal($res->json());
        foreach ($after['rows'] as &$row) $row['claude_action'] = null;
        unset($row);
        $this->assertSame($before, $after);

        // Another end date gives that day's note.
        $day = $this->rows($this->getJson('/owner/private/item-summary?start_date=2026-11-25&end_date=2026-11-27&for=owner_private'));
        $this->assertSame(self::M . '-action-day-before', $day['pahina alpha']['claude_action']);
        $this->assertNull($day['pahina beta']['claude_action']);
    }

    /**
     * Every request of an unticked role that could ask for the text. Each must answer 200: an error page proves nothing.
     * /owner/private/data isn't here: its SQL ("::int") can't run on SQLite, so it was only read (amendment 2).
     *
     * @return array<string, array{0: string}>
     */
    public static function requests(): array
    {
        $out = [];
        foreach ([
            '', '&for=owner_private', '&for=owner_private&refresh=1', '&for=owner_private&async=1', '&for=owner_private&view_as=ceo',
            '&for=owner_private&view_as=marketing', '&for=owner_private&role=CEO&is_ceo=1&isCEO=1', '&for=item', '&for=1', '&for=',
            '&for[]=owner_private', '&claude_action=1', '&visible_by_role[Marketing][]=claude_action:ticked',
        ] as $q) $out['summary' . $q] = [self::SUMMARY . $q];
        foreach (['', '&for=owner_private', '&for=owner_private&view_as=ceo'] as $q) {
            $out['days' . $q] = [self::DAYS . $q];
            $out['breakdown page' . $q] = [self::BREAKDOWN . $q];
            $out['matrix' . $q] = ['/owner/private/breakdown?' . self::RANGE . $q];
        }
        foreach (['/owner/private', '/owner/private?view_as=ceo', '/owner/private?for=owner_private', '/owner/private?sort=claude_action',
            '/owner/private?item=Zorblat', '/item', '/item?layout=old', '/item?layout=original', '/item/photo',
            '/owner/private/item-summary?date=' . self::END . '&for=owner_private',
            '/owner/private/item-summary?start_date=' . self::END . '&end_date=2026-11-25&for=owner_private',
            '/owner/private/item-summary?' . self::RANGE . '&partial_date=' . self::TODAY . '&for=owner_private',
            '/owner/private/ad-delivery?' . self::RANGE . '&pages[]=Pahina%20Alpha',
            '/owner/private/action/logs?page_key=pahina+alpha&ts_date=' . self::END] as $url) $out[$url] = [$url];

        return $out;
    }

    #[DataProvider('requests')]
    public function test_S_339_2_2_a_role_that_is_not_ticked_never_gets_the_text(string $url): void
    {
        foreach (self::TEAM as $role) {
            $this->tick(self::other($role));   // the other role's tick is not this role's
            $this->assertNoText($this->as($role)->get($url)->assertOk()->getContent(), "{$role} {$url}");
        }
        foreach ([null, ['visible_by_role' => ['Marketing Staff 1' => ['claude_action'], self::OIC => ['claude_action']]]] as $old) {
            DB::table('app_settings')->where('key', 'owner_private_cols')->delete();
            if ($old) DB::table('app_settings')->insert(['key' => 'owner_private_cols', 'value' => json_encode($old)]);
            foreach (self::TEAM as $role) {
                $this->assertNoText($this->as($role)->get($url)->assertOk()->getContent(), "{$role} {$url} " . ($old ? 'old data' : 'nothing saved'));
            }
        }
    }

    /** Requests that are not the /owner/private one: a ticked role gets no text from them either. */
    #[DataProvider('team')]
    public function test_S_339_2_3_a_ticked_role_gets_the_text_only_in_the_owner_private_request(string $role): void
    {
        $this->tick(...self::TEAM);
        foreach (self::requests() as $name => [$url]) {
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (str_contains($url, '/item-summary') && ($query['for'] ?? null) === 'owner_private') continue;
            $this->assertNoText($this->as($role)->get($url)->assertOk()->getContent(), "{$role} {$name}");
        }
    }

    #[DataProvider('team')]
    public function test_S_339_2_4_the_other_pages_are_the_same_with_and_without_a_tick(string $role): void
    {
        $urls = ['/item', '/item?layout=old', '/item?layout=original', '/item/photo', self::BREAKDOWN, '/owner/private/breakdown?' . self::RANGE];
        $get = function () use ($role, $urls): array {
            $out = [];
            foreach ($urls as $u) $out[$u] = $this->page($role, $u);
            foreach ([self::SUMMARY, self::DAYS, self::DAYS . '&for=owner_private'] as $u) $out[$u] = self::normal($this->as($role)->getJson($u)->assertOk()->json());

            return $out;
        };
        $this->tick();
        $off = $get();
        $this->tick(...self::TEAM);
        $on = $get();

        foreach ($off as $u => $answer) $this->assertTrue($answer === $on[$u], "{$role} {$u} changed with the tick");
        foreach (['Claude Action', 'claude_source', "x-text=\"r.claude_action\""] as $s) {
            $this->assertStringNotContainsString($s, $on[self::BREAKDOWN]);
            $this->assertStringNotContainsString($s, $on['/item']);
        }
        // The pages that use the same JSON do not send the /owner/private request.
        foreach (['item/index', 'item/photo', 'owner/private-breakdown'] as $view) {
            $this->assertStringNotContainsString("'owner_private')", file_get_contents(resource_path("views/{$view}.blade.php")), $view);
        }
    }

    /** The hidden list and the column ids of defaultCols() in a page. */
    private function columns(string $html): array
    {
        $this->assertSame(1, preg_match('/window\.__OWNER_PRIVATE_COLS__ = (\{.*\});/', $html, $m));
        $a = strpos($html, 'defaultCols() {');
        preg_match_all("/\{ id:'([a-z0-9_]+)', label:([^,]+),/", substr($html, $a, strpos($html, 'initCols()', $a) - $a), $c);

        return [json_decode($m[1], true)['hidden'], array_combine($c[1], $c[2])];
    }

    #[DataProvider('team')]
    public function test_S_339_2_5_the_page_source_of_a_ticked_and_an_unticked_role(string $role): void
    {
        $this->tick();
        $nobody = $this->page($role, '/owner/private');
        $this->tick(self::other($role));
        $this->assertTrue($nobody === $this->page($role, '/owner/private'), "the other role's tick changed the page of {$role}");
        [$hidden, $cols] = $this->columns($nobody);
        $this->assertContains('claude_action', $hidden);
        $this->assertArrayNotHasKey('claude_action', $cols);
        foreach (['Claude Action', 'row.claude_', "'for'", 'claude-text-start', ':ticked'] as $s) {
            $this->assertStringNotContainsString($s, $nobody);
        }

        $this->tick($role);
        $html = $this->page($role, '/owner/private');
        [$hidden, $cols] = $this->columns($html);
        $this->assertSame("'Claude Action'", $cols['claude_action'] ?? null);
        $this->assertNotContains('claude_action', $hidden);
        foreach (['claude_reason', 'ceo_action', 'ceo_reason'] as $id) {
            $this->assertContains($id, $hidden);
            $this->assertArrayNotHasKey($id, $cols);
        }
        $this->assertSame(1, substr_count($html, "qs.set('for', 'owner_private');"));
        $a = strpos($html, '<!-- claude-text-start -->');
        $b = strpos($html, '<!-- claude-text-end -->');
        $this->assertTrue($a !== false && $b > $a, 'missing: the text-only cell');
        $cell = substr($html, $a, $b - $a);
        $this->assertStringContainsString('x-text="row.claude_action"', $cell);
        foreach (['x-html', 'openClaudeModal', '✎', 'claude_source', 'claude_at', 'claude_reason', 'fetch('] as $s) {
            $this->assertStringNotContainsString($s, $cell);
        }
        // No edit button, window, route, reason, source, time or CEO note anywhere in the page.
        foreach (['Claude Reason', 'CEO Action', 'CEO Reason', 'claude-action', 'ceo-action', 'openClaudeModal', 'openCeoModal', 'saveClaudeNote',
            'claudeModal', 'ceoModal', 'claude-modal', 'claude-cells', 'ceo-cells', 'row.claude_reason', 'row.claude_source', 'row.claude_at',
            'row.ceo_', "+ '_source'", "+ '_at'", ':ticked', self::M] as $s) {
            $this->assertStringNotContainsString($s, $html, $s);
        }
        $this->assertSame(0, preg_match('/\sx-html\s*=/', $html));
    }

    /** @return array<string, array{0: string, 1: string}> role as stored in the employee profile, the role it counts as */
    public static function spellings(): array
    {
        return ['en dash' => ['Marketing – OIC', self::OIC], 'spaces and case' => ['  marketing  -  oic ', self::OIC], 'em dash' => ['MARKETING—OIC', self::OIC],
            'Marketing Staff 1' => [' MARKETING ', 'Marketing Staff 1']];
    }

    #[DataProvider('spellings')]
    public function test_S_339_2_6_the_real_role_decides_however_it_is_spelled(string $stored, string $role): void
    {
        $this->tick(self::other($role));
        $this->assertNoText($this->as($stored)->getJson(self::FOR_PAGE)->assertOk()->getContent(), $stored);
        $this->assertStringNotContainsString('Claude Action', $this->page($stored, '/owner/private'));
        $this->tick($role);
        $this->assertSame(self::ALPHA, $this->rows($this->as($stored)->getJson(self::FOR_PAGE))['pahina alpha']['claude_action']);
        $this->assertStringContainsString('Claude Action', $this->page($stored, '/owner/private'));
    }

    public function test_S_339_2_7_the_page_asks_for_the_text_on_load_refresh_and_every_poll(): void
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');

        $urls = function (string $role): array {
            $html = $this->page($role, '/owner/private');
            $a = strpos($html, 'async load(forceRefreshFlag, pollSeq){');
            $body = substr($html, $a, strpos($html, '// "Calculating…" line', $a) - $a);
            $js = 'const urls=[];globalThis.history={replaceState(a,b,u){if(u.includes("for="))urls.push("ADDRESS BAR")}};let n=0;'
                . 'globalThis.fetch=async(u)=>{urls.push(u);return ++n===1?{status:202,ok:true,json:async()=>({})}:{status:200,ok:true,json:async()=>({rows:[]})}};'
                . 'let next=null;globalThis.setTimeout=(f)=>{next=f;return 1};globalThis.clearTimeout=()=>{};'
                . 'const o={loadSeq:0,startDate:"2026-11-25",endDate:"2026-11-28",' . rtrim(rtrim($body), ',') . '};'
                . '(async()=>{await o.load();await next();await o.load(true);console.log(JSON.stringify(urls))})();';
            $p = new Process(['node', '-e', $js]);
            $p->mustRun();

            return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        };
        $this->tick('Marketing Staff 1');

        $ticked = $urls('Marketing Staff 1');
        $this->assertCount(3, $ticked);   // the load, its poll after a 202, the Refresh button
        foreach ($ticked as $u) $this->assertStringContainsString('for=owner_private', $u);
        $this->assertStringContainsString('refresh=1', $ticked[2]);
        foreach ([self::OIC, 'CEO'] as $role) {
            foreach ($urls($role) as $u) $this->assertStringNotContainsString('for=', $u, $role);
        }
    }

    // ── S-339.3 Never mixed ──────────────────────────────────────────────

    /** Every value in the cache, as text: no note text may ever be stored. */
    private function assertCacheHasNoText(string $msg): void
    {
        $store = Cache::getStore();
        $storage = (new \ReflectionProperty($store, 'storage'))->getValue($store);
        $this->assertNotEmpty($storage, "{$msg}: the caches are warm");
        $this->assertNoText(serialize($storage), "{$msg} (cache)");
    }

    /** @return array<string, array{0: list<string>}> */
    public static function orders(): array
    {
        $out = [];
        foreach ([['CEO', 'Marketing Staff 1', self::OIC], ['CEO', self::OIC, 'Marketing Staff 1'], ['Marketing Staff 1', 'CEO', self::OIC],
            ['Marketing Staff 1', self::OIC, 'CEO'], [self::OIC, 'CEO', 'Marketing Staff 1'], [self::OIC, 'Marketing Staff 1', 'CEO']] as $o) $out[implode(', ', $o)] = [$o];

        return $out;
    }

    #[DataProvider('orders')]
    public function test_S_339_3_1_warm_caches_never_mix_roles_or_settings(array $order): void
    {
        $check = function (array $ticked, string $msg) use ($order): void {
            foreach (['', '&refresh=1', ''] as $q) {
                foreach ($order as $role) {
                    $body = $this->as($role)->getJson(self::FOR_PAGE . $q)->assertOk()->getContent();
                    if ($role === 'CEO') {
                        foreach (['-action-alpha', '-reason', '-source', '-ceo-action', '-ceo-reason', '-ceo-source'] as $s) {
                            $this->assertStringContainsString(self::M . $s, $body, "{$msg}: CEO {$s}");
                        }
                    } elseif (in_array($role, $ticked, true)) {
                        $this->assertStringContainsString(self::M . '-action-alpha', $body, "{$msg}: {$role}");
                        $this->assertDoesNotMatchRegularExpression('/' . self::M . '-(reason|source|ceo)/', $body, "{$msg}: {$role}");
                    } else {
                        $this->assertNoText($body, "{$msg}: {$role}");
                    }
                }
                $this->assertCacheHasNoText($msg);
            }
        };

        $this->tick('Marketing Staff 1');
        $check(['Marketing Staff 1'], 'Marketing ticked');
        $this->assertSame('hit', $this->as('Marketing Staff 1')->getJson(self::FOR_PAGE)->json('_cache'));   // the heavy numbers came from the cache
        $this->tick(self::OIC);
        $check([self::OIC], 'OIC instead');
        $this->tick();
        $check([], 'unticked');
        $this->tick(...self::TEAM);
        $check(self::TEAM, 'both');
        Carbon::setTestNow(Carbon::now()->addMinutes(90));   // today's and the checked days' entries are old
        $check(self::TEAM, 'expired');
        Cache::flush();
        $this->tick();
        $check([], 'empty caches, unticked');
    }

    public function test_S_339_3_2_a_changed_note_and_an_untick_show_on_the_next_load(): void
    {
        $this->tick('Marketing Staff 1');
        $this->assertStringContainsString('-action-alpha', $this->as('Marketing Staff 1')->getJson(self::FOR_PAGE)->getContent());

        $this->as('CEO')->postJson('/owner/private/claude-action', ['page_key' => 'pahina alpha', 'ts_date' => self::END,
            'action' => self::M . '-changed', 'reason' => self::M . '-reason'])->assertOk();
        $row = $this->rows($this->as('Marketing Staff 1')->getJson(self::FOR_PAGE))['pahina alpha'];
        $this->assertSame([self::M . '-changed', null, null, null], [$row['claude_action'], $row['claude_reason'], $row['claude_at'], $row['claude_source']]);

        $this->tick();
        $this->assertNoText($this->as('Marketing Staff 1')->getJson(self::FOR_PAGE)->assertOk()->getContent(), 'unticked');
        $this->assertStringNotContainsString('Claude Action', $this->page('Marketing Staff 1', '/owner/private'));
    }

    public function test_S_339_3_3_a_setting_that_cannot_be_read_is_hidden_in_the_page_and_the_json(): void
    {
        $this->tick(...self::TEAM);
        foreach (self::TEAM as $role) $this->as($role)->getJson(self::FOR_PAGE)->assertOk();   // warm
        $good = DB::table('app_settings')->where('key', 'owner_private_cols')->value('value');

        foreach (['{"visible_by_role":{"Marketing Staff 1":["claude_action:ticked"]', 'null', '[]', '7', ''] as $bad) {
            DB::table('app_settings')->where('key', 'owner_private_cols')->update(['value' => $bad]);
            foreach (self::TEAM as $role) {
                $this->assertNoText($this->as($role)->getJson(self::FOR_PAGE)->assertOk()->getContent(), "{$role} {$bad}");
                $this->assertStringNotContainsString('Claude Action', $this->page($role, '/owner/private'), "{$role} {$bad}");
            }
        }

        // The read itself fails, only for this row: the rest of the answer still comes, without the text.
        DB::table('app_settings')->where('key', 'owner_private_cols')->update(['value' => $good]);
        $failed = 0;
        DB::connection()->beforeExecuting(function ($sql, $bindings) use (&$failed) {
            if ($failed >= 0 && str_contains($sql, 'app_settings') && in_array('owner_private_cols', $bindings, true)) {
                $failed++;
                throw new \RuntimeException('the setting cannot be read');
            }
        });
        foreach (self::TEAM as $i => $role) {
            $this->assertNoText($this->as($role)->getJson(self::FOR_PAGE)->assertOk()->getContent(), "{$role} failed read");
            $this->assertSame($i + 1, $failed, 'the read was tried, and failed');
        }
        $failed = -1;
        $this->assertStringContainsString('-action-alpha', $this->as('Marketing Staff 1')->getJson(self::FOR_PAGE)->getContent());
    }

    /** @return array<string, array{0: array<string, list<string>>, 1: string}> the saved lists, and what the CEO does on the page before Save */
    public static function unticks(): array
    {
        $oic = self::OIC;
        $reset = 's.resetDefaults();';

        return [
            'Marketing has only Claude Action, unticked' => [['Marketing Staff 1' => ['claude_action'], $oic => []], 's.toggleRoleVisible("claude_action","Marketing Staff 1",false);'],
            'OIC has only Claude Action, unticked'       => [['Marketing Staff 1' => [], $oic => ['claude_action']], 's.toggleRoleVisible("claude_action","Marketing - OIC",false);'],
            'both have only Claude Action, unticked'     => [['Marketing Staff 1' => ['claude_action'], $oic => ['claude_action']], 'for(const r of s.roles)s.toggleRoleVisible("claude_action",r,false);'],
            'Reset to defaults, one role'                => [['Marketing Staff 1' => ['claude_action'], $oic => []], $reset],
            'Reset to defaults, one role, other columns' => [['Marketing Staff 1' => ['orders', 'action'], $oic => ['orders', 'action', 'claude_action']], $reset],
            'Reset to defaults, both, other columns'     => [['Marketing Staff 1' => ['orders', 'claude_action'], $oic => ['orders', 'action', 'claude_action']], $reset],
        ];
    }

    /** Amendment 2, C1: from the page's own script and the real save route to every answer of both roles. */
    #[DataProvider('unticks')]
    public function test_S_339_3_4_an_untick_that_leaves_both_roles_without_columns_is_saved(array $lists, string $steps): void
    {
        $this->as('CEO')->postJson('/owner/column-settings/save', ['table' => 'owner_private', 'visible_by_role' => $lists])->assertOk();
        foreach (self::TEAM as $role) {
            $has = in_array('claude_action', $lists[$role], true);
            $this->assertSame($has, str_contains($this->as($role)->getJson(self::FOR_PAGE)->assertOk()->getContent(), self::M), "{$role} before");
        }

        [, $sent] = $this->runSettingsScript($this->page('CEO', '/owner/column-settings/owner-private'), $steps);
        $answer = $this->as('CEO')->postSettingsForm($sent);

        $row = json_decode((string) DB::table('app_settings')->where('key', 'owner_private_cols')->value('value'), true);
        $this->assertSame([self::OIC => [], 'Marketing Staff 1' => []], $row['visible_by_role'], 'saved row');
        $this->assertSame($row, $answer->json('config'), 'the answer says what was saved');
        foreach (self::TEAM as $role) {
            $this->assertNoText($this->as($role)->getJson(self::FOR_PAGE)->assertOk()->getContent(), "{$role} item-summary");
            $this->assertStringNotContainsString('Claude Action', $this->page($role, '/owner/private'), "{$role} page");
        }
        [$shown] = $this->runSettingsScript($this->page('CEO', '/owner/column-settings/owner-private'), 'out=s.roles.map(r=>s.isVisibleForRole("claude_action",r));');
        $this->assertSame([false, false], $shown, 'the boxes after a reload');
    }

    // ── S-339.4 Nothing else ─────────────────────────────────────────────

    #[DataProvider('team')]
    public function test_S_339_4_1_a_ticked_role_still_cannot_edit_or_open_ceo_pages(string $role): void
    {
        $this->tick(...self::TEAM);
        $tables = ['page_day_claude_actions', 'page_day_claude_action_logs', 'page_day_ceo_actions', 'page_day_ceo_action_logs'];
        $before = array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toArray(), $tables);

        foreach (['claude-action', 'ceo-action'] as $route) {
            $res = $this->as($role)->postJson("/owner/private/{$route}", ['page_key' => 'pahina alpha', 'ts_date' => self::END, 'action' => 'x', 'reason' => 'y', 'for' => 'owner_private']);
            $this->assertNoText($res->assertNotFound()->getContent(), $route);
        }
        foreach (['/owner/private/snapshots', '/owner/private/snapshots/1', '/owner/private/daily', '/owner/column-settings/owner-private'] as $url) {
            $this->assertNoText($this->as($role)->get($url)->assertNotFound()->getContent(), $url);
        }
        $this->as($role)->postJson('/owner/private/snapshots', ['payload' => ['rows' => []]])->assertNotFound();
        $this->assertEquals($before, array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->toArray(), $tables));
    }

    public function test_S_339_4_2_the_ceo_gets_the_same_answers_whatever_is_ticked(): void
    {
        $get = function (): array {
            $out = [];
            foreach (['/owner/private', '/item', self::BREAKDOWN] as $u) $out[$u] = $this->page('CEO', $u);
            foreach ([self::SUMMARY, self::FOR_PAGE, self::SUMMARY . '&view_as=marketing', self::DAYS] as $u) {
                $out[$u] = self::normal($this->as('CEO')->getJson($u)->assertOk()->json());
            }

            return $out;
        };
        $this->tick();
        $off = $get();
        $this->tick(...self::TEAM);
        foreach ($get() as $u => $answer) $this->assertTrue($answer === $off[$u], $u);
        $this->assertTrue($off[self::SUMMARY] === $off[self::FOR_PAGE]);
        $alpha = collect($off[self::SUMMARY]['rows'])->firstWhere('page_key', 'pahina alpha');
        $this->assertSame([self::ALPHA, self::M . '-reason', '2026-11-28 09:31', self::M . '-source'],
            [$alpha['claude_action'], $alpha['claude_reason'], $alpha['claude_at'], $alpha['claude_source']]);
        $this->assertStringContainsString("openClaudeModal(row, 'action')", $off['/owner/private']);
        $this->assertStringNotContainsString('claude-text-start', $off['/owner/private']);
    }

    public function test_S_339_4_3_view_as_marketing_follows_marketings_tick_with_a_text_only_cell(): void
    {
        $url = '/owner/private?view_as=marketing';
        $guard = "hiddenSet.add('claude_action');";
        $this->tick(self::OIC);   // only Marketing's tick counts
        $off = $this->page('CEO', $url);
        $this->assertContains('claude_action', $this->columns($off)[0]);
        $this->assertStringContainsString($guard, $off);
        $this->assertStringNotContainsString('claude-text-start', $off);

        $this->tick('Marketing Staff 1');
        $on = $this->page('CEO', $url);
        $hidden = $this->columns($on)[0];
        $this->assertNotContains('claude_action', $hidden);
        foreach (['claude_reason', 'ceo_action', 'ceo_reason'] as $id) {
            $this->assertContains($id, $hidden);
            $this->assertStringContainsString("hiddenSet.add('{$id}');", $on);
        }
        $this->assertStringNotContainsString($guard, $on);
        $this->assertSame(1, substr_count($on, "col.id==='claude_action'\""), 'one cell, the text-only one');
        $this->assertStringContainsString('<!-- claude-text-start -->', $on);
        $this->assertStringNotContainsString("openClaudeModal(row, 'action')", $on);
        $this->assertStringNotContainsString("+ '_source'", $on);
    }

    public function test_S_339_4_4_other_roles_and_signed_out_users_get_nothing(): void
    {
        $this->tick(...self::TEAM);
        $urls = ['/owner/private', '/owner/private?view_as=marketing', self::FOR_PAGE, self::DAYS . '&for=owner_private', self::BREAKDOWN, '/item', '/item/photo'];
        foreach (['Encoder', 'Marketing Head', 'Marketing OIC', ''] as $role) {
            foreach ($urls as $u) $this->assertNoText($this->as($role)->get($u)->assertNotFound()->getContent(), "{$role} {$u}");
        }
        auth()->forgetGuards();
        auth()->logout();
        foreach ($urls as $u) {
            $this->assertNoText($this->get($u)->assertRedirect()->getContent(), "signed out {$u}");
            $this->assertNoText($this->getJson($u)->assertUnauthorized()->getContent(), "signed out {$u}");
        }
    }

    public function test_S_339_4_5_only_claude_action_can_be_opened_in_the_column_list(): void
    {
        $ids = fn (array $cols) => array_column($cols, 'id');
        $columns = \App\Support\OwnerPrivateColumns::class;
        $this->assertSame(['claude_action'], array_values(array_diff($ids($columns::forPage(false, null, true)), $ids($columns::forPage(false)))));
        $this->assertSame($columns::forPage(true), $columns::forPage(true, null, true));
        $this->assertSame(['claude_reason', 'ceo_action', 'ceo_reason'], OwnerColumnSettingsController::CEO_ONLY);
        $this->assertSame(['claude_action'], OwnerColumnSettingsController::CEO_ONLY_UNTIL_TICKED);
    }
}
