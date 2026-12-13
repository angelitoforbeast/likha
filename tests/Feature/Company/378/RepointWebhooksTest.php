<?php

namespace Tests\Feature\Company\S378;

use App\Services\PageSettings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378: forbeast:repoint-webhooks --company=likha points each Likha gateway page's events webhook at Likha's events
 * URL (https://incepxion.pro after likhaaitech.com is dropped), with the page's own token. Forbeast is a fake that keeps
 * each page's webhook. Shop L1 and L2 point at likhaaitech.com, L3 is already at incepxion.pro, L4's gateway answers 500,
 * L5 is on incepxionbot; Shop I (Incepxion) is never touched.
 */
class RepointWebhooksTest extends ChatblastTestCase
{
    use SecondCompany;

    private const GW = 'https://gw.example.test/api';
    private const IXB = 'https://ixb.example.test/api';
    private const OLD = 'https://likhaaitech.com/api/gateway/events';
    private const NEW = 'https://incepxion.pro/api/gateway/events';

    /** @var array<string, ?string> "<base>/<page id>" => the webhook Forbeast has */
    private array $hooks = [];

    /** @var array<string, true> "<base>/<page id>" whose PUT answers ok but keeps the old webhook (read back: mismatch) */
    private array $sticky = [];

    /** @var array<string, true> page ids whose gateway answers 429 (too many requests) */
    private array $limited = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.gateway.url' => self::GW, 'services.gateway.key' => '', 'services.incepxionbot.url' => self::IXB, 'services.incepxionbot.key' => '']);
        $this->likhaOnIncepxion();
        $pages = ['Shop L1' => ['1001', 'likha', 'forbeast', self::OLD], 'Shop L2' => ['1002', 'likha', 'forbeast', self::OLD],
            'Shop L3' => ['1003', 'likha', 'forbeast', self::NEW], 'Shop L4' => ['1004', 'likha', 'forbeast', self::OLD],
            'Shop L5' => ['1005', 'likha', 'incepxionbot', self::OLD . '/incepxionbot'], 'Shop I' => ['2001', 'incepxion', 'forbeast', 'https://incepxion.pro/api/gateway/events']];
        foreach ($pages as $page => [$id, $co, $gw, $hook]) $this->addPage($page, $id, $co, $gw, $hook);
        $this->oneAddress();
        Http::fake(function (HttpRequest $r) {
            $url = $r->url();
            foreach (array_keys($this->limited) as $id) if (str_contains($url, "/v1/pages/$id")) return Http::response(['error' => ['message' => 'Too many requests.']], 429);
            if (str_contains($url, '/v1/pages/1004')) return Http::response(['error' => ['message' => 'Gateway down.']], 500);
            foreach ($this->hooks as $base => $hook) {
                if ($url === $base && $r->method() === 'GET') {
                    return Http::response(['id' => substr($base, -4), 'name' => 'x', 'connected' => true, 'webhook' => $hook === null ? null : ['url' => $hook], 'can_send' => true]);
                }
                if ($url === $base . '/webhook' && $r->method() === 'PUT') {
                    if (!isset($this->sticky[$base])) $this->hooks[$base] = $r['url'];

                    return Http::response(['ok' => true]);
                }
            }

            return Http::response([], 404);
        });
    }

    private function addPage(string $page, string $id, string $co, string $gw, ?string $hook): void
    {
        $this->page($page, $id);
        $this->tagPage($page, $co);
        app(PageSettings::class)->set($page, $gw, 'token', 'tok-' . $id, true);
        $this->hooks[($gw === 'forbeast' ? self::GW : self::IXB) . '/v1/pages/' . $id] = $hook;
    }

    private function puts(): array
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === 'PUT')->map(fn ($p) => [$p[0]->url(), $p[0]['url'], $p[0]->header('Authorization')[0] ?? null])->values()->all();
    }

    public function test_378_dry_run_lists_current_and_target_hosts_and_writes_nothing(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--dry-run' => true, '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [forbeast]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('Shop L3 [forbeast]: incepxion.pro -> incepxion.pro: already')
            ->expectsOutputToContain('Shop L4 [forbeast]: failed')
            ->expectsOutput('Shop L5 [incepxionbot]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('likha: 3 to repoint, 1 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame([], $this->puts());
    }

    public function test_378_repoints_each_page_with_its_own_token_fails_one_clearly_and_is_safe_to_rerun(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [forbeast]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('Shop L2 [forbeast]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('Shop L3 [forbeast]: incepxion.pro -> incepxion.pro: already')
            ->expectsOutputToContain('Shop L4 [forbeast]: failed')
            ->expectsOutput('Shop L5 [incepxionbot]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 3 ok, 0 mismatch, 1 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame([
            [self::GW . '/v1/pages/1001/webhook', self::NEW, 'Bearer tok-1001'],
            [self::GW . '/v1/pages/1002/webhook', self::NEW, 'Bearer tok-1002'],
            [self::IXB . '/v1/pages/1005/webhook', self::NEW . '/incepxionbot', 'Bearer tok-1005'],
        ], $this->puts());
        $s = app(PageSettings::class);
        $this->assertSame(64, strlen((string) $s->get('Shop L1', 'forbeast', 'webhook_secret')), 'the new webhook secret is kept');
        $this->assertStringStartsWith('ok', (string) $s->get('Shop L1', 'forbeast', 'token_status'));
        $this->assertSame('https://incepxion.pro/api/gateway/events', $this->hooks[self::GW . '/v1/pages/2001'], 'Incepxion\'s page is not touched');

        // Again: nothing left to write but the failing page.
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('likha: 0 ok, 0 mismatch, 4 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);
        $this->assertCount(3, $this->puts(), 'no new webhook write');
    }

    public function test_378_an_unknown_company_is_refused(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'nobody', '--sleep-ms' => 0])->assertExitCode(1);
    }

    public function test_378_page_by_name_or_id_with_dry_run_lists_only_those_pages(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['shop l2', '1005'], '--dry-run' => true, '--sleep-ms' => 0])
            ->expectsOutput('Shop L2 [forbeast]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('Shop L5 [incepxionbot]: likhaaitech.com -> incepxion.pro: would repoint')
            ->doesntExpectOutputToContain('Shop L1')
            ->expectsOutput('likha: 2 to repoint, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(0);

        $this->assertSame([], $this->puts());
    }

    public function test_378_one_page_at_a_time_is_read_back_from_the_gateway(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['1005'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L5 [incepxionbot]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(0);

        $this->assertSame([[self::IXB . '/v1/pages/1005/webhook', self::NEW . '/incepxionbot', 'Bearer tok-1005']], $this->puts());
        // The last call for the page is the read back (GET /v1/pages/1005) after the PUT.
        $calls = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/pages/1005'))->map(fn ($p) => $p[0]->method() . ' ' . $p[0]->url())->values()->all();
        $this->assertSame('GET ' . self::IXB . '/v1/pages/1005', end($calls));
        $this->assertSame(self::OLD, $this->hooks[self::GW . '/v1/pages/1001'], 'the other pages are not touched');
    }

    public function test_378_a_page_whose_webhook_does_not_read_back_as_the_target_is_a_mismatch(): void
    {
        $this->sticky[self::GW . '/v1/pages/1002'] = true;

        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['Shop L2', 'Shop L1'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [forbeast]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('Shop L2 [forbeast]: likhaaitech.com -> incepxion.pro: mismatch (webhook at likhaaitech.com)')
            ->expectsOutput('likha: 1 ok, 1 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(1);
    }

    public function test_378_a_page_named_that_is_no_gateway_page_of_the_company_fails_clearly(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['Shop I', 'Shop L1'], '--sleep-ms' => 0])
            ->expectsOutput('Shop I: failed (not a gateway page of likha)')
            ->expectsOutput('Shop L1 [forbeast]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertCount(1, $this->puts(), 'Incepxion\'s page is never written');
    }

    /** Review fix 2: only a webhook of this app (or none) is repointed; a page on transfer hold is not touched at all. */
    public function test_378_a_webhook_of_another_site_and_a_page_on_transfer_hold_are_skipped(): void
    {
        $this->addPage('Shop L6', '1006', 'likha', 'forbeast', 'https://other.example.com/hook');
        $this->addPage('Shop L7', '1007', 'likha', 'forbeast', self::OLD);
        $this->addPage('Shop L8', '1008', 'likha', 'forbeast', null);
        app(PageSettings::class)->set('Shop L7', 'transfer', 'hold', '77', false, null, true);

        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['Shop L6', 'Shop L7', 'Shop L8'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L6 [forbeast]: other.example.com -> incepxion.pro: skipped (webhook at other.example.com)')
            ->expectsOutput('Shop L7 [forbeast]: skipped (transfer hold)')
            ->expectsOutput('Shop L8 [forbeast]: none -> incepxion.pro: ok')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 2 skipped, 0 failed.')
            ->assertExitCode(0);

        $this->assertSame([[self::GW . '/v1/pages/1008/webhook', self::NEW, 'Bearer tok-1008']], $this->puts());
        $this->assertSame('https://other.example.com/hook', $this->hooks[self::GW . '/v1/pages/1006']);
        $this->assertCount(0, Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/pages/1007')), 'the held page is not even read');
    }

    /** Review minor: a 429 from the gateway stops the run and says where to resume. */
    public function test_378_a_429_from_the_gateway_stops_the_run_and_prints_where_to_resume(): void
    {
        $this->limited['1002'] = true;

        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [forbeast]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutputToContain('Shop L2 [forbeast]: failed')
            ->expectsOutput('Stopped: the gateway answered 429 (too many requests) at Shop L2. Resume with: --page="Shop L2" --page="Shop L3" --page="Shop L4" --page="Shop L5"')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        foreach (['1003', '1004', '1005'] as $id) {
            $this->assertCount(0, Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/v1/pages/' . $id)), "page {$id} is not called after the 429");
        }
    }

    /** Review minor: --sleep-ms has a floor of 200 ms between pages. */
    public function test_378_the_sleep_between_pages_is_at_least_200_ms(): void
    {
        $t = microtime(true);
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L3'], '--dry-run' => true, '--sleep-ms' => 0])->assertExitCode(0);

        $this->assertGreaterThanOrEqual(0.2, microtime(true) - $t);
    }
}
