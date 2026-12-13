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

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        config(['services.gateway.url' => self::GW, 'services.gateway.key' => '', 'services.incepxionbot.url' => self::IXB, 'services.incepxionbot.key' => '']);
        $this->likhaOnIncepxion();
        $pages = ['Shop L1' => ['1001', 'likha', 'forbeast', self::OLD], 'Shop L2' => ['1002', 'likha', 'forbeast', self::OLD],
            'Shop L3' => ['1003', 'likha', 'forbeast', self::NEW], 'Shop L4' => ['1004', 'likha', 'forbeast', self::OLD],
            'Shop L5' => ['1005', 'likha', 'incepxionbot', self::OLD . '/incepxionbot'], 'Shop I' => ['2001', 'incepxion', 'forbeast', 'https://incepxion.pro/api/gateway/events']];
        foreach ($pages as $page => [$id, $co, $gw, $hook]) {
            $this->page($page, $id);
            $this->tagPage($page, $co);
            app(PageSettings::class)->set($page, $gw, 'token', 'tok-' . $id, true);
            $this->hooks[($gw === 'forbeast' ? self::GW : self::IXB) . '/v1/pages/' . $id] = $hook;
        }
        $this->oneAddress();
        Http::fake(function (HttpRequest $r) {
            $url = $r->url();
            if (str_contains($url, '/v1/pages/1004')) return Http::response(['error' => ['message' => 'Gateway down.']], 500);
            foreach ($this->hooks as $base => $hook) {
                if ($url === $base && $r->method() === 'GET') {
                    return Http::response(['id' => substr($base, -4), 'name' => 'x', 'connected' => true, 'webhook' => $hook === null ? null : ['url' => $hook], 'can_send' => true]);
                }
                if ($url === $base . '/webhook' && $r->method() === 'PUT') {
                    $this->hooks[$base] = $r['url'];

                    return Http::response(['ok' => true]);
                }
            }

            return Http::response([], 404);
        });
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
            ->expectsOutput('likha: 3 to repoint, 1 already, 1 failed.')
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
            ->expectsOutput('likha: 3 ok, 1 already, 1 failed.')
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
            ->expectsOutput('likha: 0 ok, 4 already, 1 failed.')
            ->assertExitCode(1);
        $this->assertCount(3, $this->puts(), 'no new webhook write');
    }

    public function test_378_an_unknown_company_is_refused(): void
    {
        $this->artisan('forbeast:repoint-webhooks', ['--company' => 'nobody', '--sleep-ms' => 0])->assertExitCode(1);
    }
}
