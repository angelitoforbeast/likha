<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357, case 357.12 and section 7: both rate limits (also with several processes at once), the order of checks
 * around them, and what the log may and may not hold.
 */
class SiteReadLimitsTest extends SiteReadTestCase
{
    use RunsRaceChildren;

    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, fn (MessageLogged $m) => $this->logs[] = $m->level . ' ' . $m->message . ' ' . json_encode($m->context));
    }

    #[DataProvider('sites')]
    public function test_357_12_sixty_one_requests_from_one_ip_in_a_minute_get_429(string $site): void
    {
        $this->onSite($site);
        // Unsigned requests count too: the IP limit is the second check, before the on switch and the signature.
        for ($i = 1; $i <= 60; $i++) $this->assertError($this->send('GET', '/api/gateway/site/reads/nav'), 401, 'refused');
        $this->assertError($this->read('nav'), 429, 'slow_down');
        // Another IP isn't affected; the next minute starts again.
        $this->read('nav', '', ['server' => ['REMOTE_ADDR' => '10.9.9.9']])->assertOk();
        $this->travel(61)->seconds();
        $this->read('nav')->assertOk();
        // Refusals are logged only for the first 10 of the minute, and the 61st once.
        $refused = array_filter($this->logs, fn ($l) => str_contains($l, 'site read refused'));
        $this->assertCount(11, $refused);
    }

    #[DataProvider('sites')]
    public function test_357_12_x_forwarded_for_does_not_give_a_new_ip_count(string $site): void
    {
        $this->onSite($site);
        // Every proxy is trusted app-wide, so X-Forwarded-For would change $request->ip(); the limit uses the connection.
        for ($i = 1; $i <= 60; $i++) {
            $r = $this->send('GET', '/api/gateway/site/reads/nav', ['X-Forwarded-For' => '198.51.100.' . $i], '', ['REMOTE_ADDR' => '10.7.7.7']);
            $this->assertError($r, 401, 'refused');
        }
        $this->assertError($this->read('nav', '', ['headers' => ['X-Forwarded-For' => '203.0.113.9'], 'server' => ['REMOTE_ADDR' => '10.7.7.7']]), 429, 'slow_down');
        // The same forwarded address from another connection has its own count.
        $this->read('nav', '', ['headers' => ['X-Forwarded-For' => '198.51.100.1'], 'server' => ['REMOTE_ADDR' => '10.7.7.8']])->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_12_refusals_from_many_ips_log_at_most_sixty_lines_a_minute(string $site): void
    {
        $this->onSite($site);
        // A caller with a new address for every request still can't fill the log.
        for ($i = 1; $i <= 100; $i++) {
            $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', [], '', ['REMOTE_ADDR' => '10.5.' . intdiv($i, 250) . '.' . ($i % 250)]), 401, 'refused');
        }
        $this->assertCount(60, array_filter($this->logs, fn ($l) => str_contains($l, 'site read refused')));
    }

    #[DataProvider('sites')]
    public function test_357_12_thirty_one_reads_by_one_actor_in_a_minute_get_429(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:42,forbeast:43');
        for ($i = 1; $i <= 30; $i++) $this->read('nav', '', ['server' => ['REMOTE_ADDR' => '10.0.' . intdiv($i, 20) . '.' . $i]])->assertOk();
        $this->assertError($this->read('nav', '', ['server' => ['REMOTE_ADDR' => '10.1.1.1']]), 429, 'slow_down');
        // Another actor has its own count.
        $this->read('nav', '', ['actor' => '43', 'server' => ['REMOTE_ADDR' => '10.1.1.2']])->assertOk();
        $this->travel(61)->seconds();
        $this->read('nav', '', ['server' => ['REMOTE_ADDR' => '10.1.1.3']])->assertOk();
    }

    #[DataProvider('sites')]
    public function test_357_11_other_methods_get_405_before_anything(string $site): void
    {
        $this->onSite($site);
        DB::enableQueryLog();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $method) {
            foreach (['replies', 'results', 'nav'] as $route) {
                RecordingStore::$written = [];
                DB::flushQueryLog();
                $r = $this->read($route, $route === 'replies' ? 'date=2026-12-05' : '', ['send_method' => $method, 'method' => $method]);
                $r->assertStatus(405);
                if ($method !== 'HEAD') $this->assertSame('{"v":1,"error":"method"}', $r->getContent());
                $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
                $this->assertSame([], RecordingStore::$written, $method);
                $this->assertSame([], DB::getQueryLog(), $method);
            }
        }
    }

    public function test_357_12_the_limits_hold_when_requests_arrive_together(): void
    {
        $this->raceSetup('forbeast:42,forbeast:43');
        // IP: 4 processes × 20 unsigned requests from one IP at once → exactly 60 pass the IP check (401), 20 get 429.
        $req = ['uri' => '/api/gateway/site/reads/nav', 'headers' => [], 'ip' => '10.7.7.7'];
        $codes = array_merge(...$this->race('requests', array_fill(0, 4, ['requests' => array_fill(0, 20, $req)])));
        $this->assertSame(60, count(array_filter($codes, fn ($c) => $c === 401)), json_encode(array_count_values($codes)));
        $this->assertSame(20, count(array_filter($codes, fn ($c) => $c === 429)));

        // Actor: 4 processes × 10 signed reads from different IPs → exactly 30 succeed.
        $payloads = [];
        for ($p = 0; $p < 4; $p++) {
            $list = [];
            for ($i = 0; $i < 10; $i++) $list[] = ['uri' => '/api/gateway/site/reads/nav', 'headers' => $this->signedHeaders('nav', '', ['ts' => time() + 4]), 'ip' => "10.8.$p.$i"];
            $payloads[] = ['requests' => $list];
        }
        $codes = array_merge(...$this->race('requests', $payloads));
        $this->assertSame(['200' => 30, '429' => 10], array_map('intval', array_count_values(array_map('strval', $codes))));
    }

    #[DataProvider('sites')]
    public function test_357_12_logs_hold_no_secret_key_signature_nonce_cursor_query_or_text(string $site): void
    {
        $this->onSite($site);
        $this->page('Page Uno', '1001');
        for ($i = 0; $i < 105; $i++) {
            $this->reply(['content' => json_encode([['type' => 'text', 'text' => 'TEXT-MARKER-' . $i . ' https://LINK-MARKER.test']]), 'error' => 'Botcake said "ERR-MARKER" (HTTP 400)', 'status' => 'failed']);
        }
        $q = 'date=2026-12-05&status=failed';
        $h = $this->signedHeaders('replies', $q);
        $first = $this->send('GET', '/api/gateway/site/reads/replies?' . $q, $h);
        $cursor = json_decode($first->getContent(), true)['data']['next'];
        $this->assertNotNull($cursor);
        $this->read('replies', $q . '&cursor=' . rawurlencode($cursor))->assertOk();
        // Refusals of several kinds.
        $this->read('replies', $q, ['secret' => 'wrong']);
        $this->read('replies', $q . '&cursor=' . rawurlencode($cursor) . 'x');
        $this->read('replies', 'date=2099-01-01');
        $this->send('GET', '/api/gateway/site/reads/replies?' . $q, $h); // replay

        $all = implode("\n", $this->logs);
        $this->assertNotSame('', $all);
        $k = bin2hex(hash_hmac('sha256', 'forbeast-site-read-v1', self::SECRET, true));
        foreach ([self::SECRET, self::OTHER_SECRET, $k, substr($h['X-Site-Read-Signature'], 3), $h['X-Site-Read-Nonce'], $cursor, substr($cursor, 0, 40), 'status=failed',
            'date=2026', 'TEXT-MARKER', 'LINK-MARKER', 'ERR-MARKER', '24680135791113', 'Page Uno'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringContainsString('"route":"replies","status":200', $all);
        $this->assertStringContainsString('"reason":"refused"', $all);
        // A 422 is answered after the guard, so it is logged as an accepted read with its status.
        $this->assertStringContainsString('"route":"replies","status":422', $all);
    }
}
