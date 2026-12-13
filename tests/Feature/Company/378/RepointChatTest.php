<?php

namespace Tests\Feature\Company\S378;

use App\Models\PageSetting;
use App\Services\PageSettings;
use App\Support\BotcakeClock;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Botcake\FakeBotcakeClock;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/SecondCompany.php';

/**
 * Spec 378: botcake:repoint-chat --company=likha points the "Chat to site" card of each Likha Botcake page's Default
 * Reply at Likha's address (https://incepxion.pro after likhaaitech.com is dropped), with the page's own Botcake token,
 * and never publishes or turns a page On. Botcake is a fake that keeps each page's Default Reply blocks and published flag.
 *
 * Shop L1 (On) and L2 (Off) call likhaaitech.com; L3 is already at incepxion.pro; L4's Botcake answers 500; L5's
 * Default Reply calls another site only; Shop I is Incepxion's (also at likhaaitech.com) and is never touched.
 */
class RepointChatTest extends ChatblastTestCase
{
    use SecondCompany;

    private const OLD = 'https://likhaaitech.com/api/botcake/chat';
    private const NEW = 'https://incepxion.pro/api/botcake/chat';
    private const OTHER = 'https://other.example.com/hook';

    /** @var array<string, array> page id => the Default Reply blocks Botcake has */
    private array $blocks = [];

    /** @var array<string, bool> page id => settings.is_published */
    private array $published = [];

    /** @var array<string, true> page ids whose content POST answers ok but keeps the old blocks (read back: mismatch) */
    private array $sticky = [];

    /** @var array<string, true> page ids whose content POST also unpublishes the Default Reply */
    private array $unpublishes = [];

    /** @var array<string, true> page ids whose GET /default_reply (the published flag) answers 500 */
    private array $noPublishedRead = [];

    /** @var array<string, true> page ids whose every call answers 429 (too many requests) */
    private array $limited = [];

    /** @var array<string, true> page ids whose content was written (POST /default_reply/content) */
    private array $wrote = [];

    /** @var array<string, true> page ids whose published read answers 429 once the content is written */
    private array $after429 = [];

    /** @var array<string, true> page ids whose published read throws once the content is written */
    private array $afterThrow = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->app->instance(BotcakeClock::class, new FakeBotcakeClock());
        $this->likhaOnIncepxion();
        $pages = ['Shop L1' => ['1001', 'likha', self::OLD, '1'], 'Shop L2' => ['1002', 'likha', self::OLD, '0'],
            'Shop L3' => ['1003', 'likha', self::NEW, '1'], 'Shop L4' => ['1004', 'likha', self::OLD, '1'],
            'Shop L5' => ['1005', 'likha', self::OTHER, '1'], 'Shop I' => ['2001', 'incepxion', self::OLD, '1']];
        foreach ($pages as $page => [$id, $co, $url, $active]) {
            $this->page($page, $id);
            $this->tagPage($page, $co);
            $s = app(PageSettings::class);
            $s->set($page, 'botcake', 'token', 'bc-tok-' . $id, true);
            $s->set($page, 'botcake', 'chat.key', 'key-' . $id, true, null, true);
            $s->set($page, 'chatbot', 'active', $active, false, null, true);
            $this->blocks[$id] = $url === self::OTHER
                ? [['key' => 'other_site', 'cards' => [['plugin_id' => 'json_api', 'config' => ['method' => 'post', 'url' => $url], 'headers' => []]]]]
                : self::defaultReply($url, 'key-' . $id);
            $this->published[$id] = $active === '1';
        }
        $this->oneAddress();

        Http::fake(function (HttpRequest $r) {
            if (!preg_match('#/pages/(\d+)(/.*)$#', parse_url($r->url(), PHP_URL_PATH), $m)) return Http::response([], 404);
            [, $id, $rest] = $m;
            if (($r->header('access-token')[0] ?? null) !== 'bc-tok-' . $id) return Http::response(['success' => false, 'message' => 'Wrong token'], 401);
            if (isset($this->limited[$id])) return Http::response(['success' => false, 'message' => 'Too many requests'], 429);
            if (isset($this->noPublishedRead[$id]) && $rest === '/default_reply' && $r->method() === 'GET') return Http::response(['success' => false, 'message' => 'Busy'], 500);
            if ($id === '1004') return Http::response(['success' => false, 'message' => 'Botcake down'], 500);
            if ($rest === '/default_reply/content' && $r->method() === 'GET') {
                return Http::response(['name' => 'Default reply', 'status' => 'published', 'blocks' => $this->blocks[$id]]);
            }
            if ($rest === '/default_reply/content' && $r->method() === 'POST') {
                $this->wrote[$id] = true;
                if (!isset($this->sticky[$id])) $this->blocks[$id] = $r['blocks'];
                if (isset($this->unpublishes[$id])) $this->published[$id] = false;

                return Http::response(['success' => true]);
            }
            if (isset($this->wrote[$id], $this->after429[$id]) && $rest === '/default_reply' && $r->method() === 'GET') return Http::response(['success' => false, 'message' => 'Too many requests'], 429);
            if (isset($this->wrote[$id], $this->afterThrow[$id]) && $rest === '/default_reply' && $r->method() === 'GET') throw new \RuntimeException('Botcake client broke');
            if ($rest === '/default_reply' && $r->method() === 'GET') {
                return Http::response(['success' => true, 'settings' => ['is_published' => $this->published[$id], 'unlimit_default_reply' => true]]);
            }
            if ($rest === '/default_reply' && $r->method() === 'POST') {
                $this->published[$id] = (bool) ($r['update']['is_published'] ?? $this->published[$id]);

                return Http::response(['success' => true]);
            }

            return Http::response([], 404);
        });
    }

    /** A Default Reply as Botcake keeps it: a greeting block and the "Chat to site" block with the page's key. */
    private static function defaultReply(string $url, string $key): array
    {
        $pad = ['key' => '', 'value' => ''];

        return [
            ['key' => 'greeting', 'cards' => [['plugin_id' => 'text', 'text' => 'Hi po!']]],
            ['key' => 'chat_to_site', 'title' => 'Chat to site', 'cards' => [['plugin_id' => 'json_api', 'config' => ['method' => 'post', 'url' => $url],
                'headers' => [['key' => 'X-Chat-Key', 'value' => $key], $pad, $pad], 'body' => '{"psid":"{{psid}}"}']]],
        ];
    }

    /** @return array<int, array{0: string, 1: string}> [method, path] of each Botcake call that writes */
    private function writes(): array
    {
        return Http::recorded(fn (HttpRequest $r) => $r->method() === 'POST')->map(fn ($p) => [$p[0]->method(), parse_url($p[0]->url(), PHP_URL_PATH)])->values()->all();
    }

    /** @return array<int, string> the page ids Botcake was called for (reads and writes) */
    private function touched(): array
    {
        return Http::recorded()->map(fn ($p) => preg_match('#/pages/(\d+)/#', $p[0]->url(), $m) ? $m[1] : '?')->unique()->sort()->values()->all();
    }

    public function test_378_dry_run_lists_hosts_and_on_off_and_writes_nothing(): void
    {
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--dry-run' => true, '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('Shop L3 [On]: incepxion.pro -> incepxion.pro: already')
            ->expectsOutputToContain('Shop L4 [On]: failed (')
            ->expectsOutput('Shop L5 [On]: skipped (no chat block of this app; it calls other.example.com)')
            ->expectsOutput('likha: 2 to repoint, 1 already, 1 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame([], $this->writes());
        $this->assertNotContains('2001', $this->touched(), 'an Incepxion page is never read for --company=likha');
        $this->assertSame(self::OLD, $this->blocks['1001'][1]['cards'][0]['config']['url']);
    }

    public function test_378_run_rewrites_the_chat_url_only_with_each_pages_own_token_and_is_rerun_safe(): void
    {
        $before = $this->blocks['1001'];
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('Shop L3 [On]: incepxion.pro -> incepxion.pro: already')
            ->expectsOutput('likha: 2 ok, 0 mismatch, 1 already, 1 skipped, 1 failed.')
            ->assertExitCode(1);

        // Only the url changed: the greeting block, the key header and the body are as they were.
        $after = $before;
        $after[1]['cards'][0]['config']['url'] = self::NEW;
        $this->assertSame($after, $this->blocks['1001']);
        $this->assertSame('key-1002', $this->blocks['1002'][1]['cards'][0]['headers'][0]['value']);
        $this->assertSame(self::OTHER, $this->blocks['1005'][0]['cards'][0]['config']['url'], 'another site\'s card is never rewritten');
        $this->assertSame(self::OLD, $this->blocks['2001'][1]['cards'][0]['config']['url'], 'Incepxion\'s page is untouched');
        $this->assertNotContains('2001', $this->touched());
        $this->assertSame([['POST', '/api/public_api/v1/pages/1001/default_reply/content'], ['POST', '/api/public_api/v1/pages/1002/default_reply/content']], $this->writes());
        // The fake answers 401 to any other token, so both writes used the page's own token.

        Http::fake(); // keep the stub, reset the record
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: incepxion.pro -> incepxion.pro: already')
            ->expectsOutput('likha: 0 ok, 0 mismatch, 3 already, 1 skipped, 1 failed.')
            ->assertExitCode(1);
        $this->assertSame([], $this->writes(), 'a rerun writes nothing');
    }

    public function test_378_an_off_page_stays_off_and_nothing_is_published(): void
    {
        $rows = PageSetting::where('provider', 'chatbot')->where('key', 'active')->count();
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L2', 'Shop L1'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 2 ok, 0 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(0);

        $s = app(PageSettings::class);
        $this->assertSame('0', $s->get('Shop L2', 'chatbot', 'active'), 'the Off page is still Off here');
        $this->assertFalse($this->published['1002'], 'and still unpublished in Botcake');
        $this->assertSame('1', $s->get('Shop L1', 'chatbot', 'active'));
        $this->assertTrue($this->published['1001']);
        $this->assertSame($rows, PageSetting::where('provider', 'chatbot')->where('key', 'active')->count(), 'no On/Off row written');
        foreach ($this->writes() as [, $path]) $this->assertStringEndsWith('/default_reply/content', $path, 'never the publish call');
        $this->assertSame(self::NEW, $this->blocks['1002'][1]['cards'][0]['config']['url']);
    }

    public function test_378_page_only_touches_the_named_pages(): void
    {
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L2'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: ok')
            ->doesntExpectOutputToContain('Shop L1')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(0);

        $this->assertSame(['1002'], $this->touched(), 'only the named page is read or written');
        $this->assertSame(self::OLD, $this->blocks['1001'][1]['cards'][0]['config']['url']);

        // By page id, with --dry-run; a page of another company is refused and counted.
        Http::fake();
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['1001', 'Shop I'], '--dry-run' => true, '--sleep-ms' => 0])
            ->expectsOutput('Shop I: failed (not a Botcake page of likha)')
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: would repoint')
            ->expectsOutput('likha: 1 to repoint, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);
        $this->assertSame(['1001'], $this->touched());
        $this->assertSame([], $this->writes());
    }

    public function test_378_a_write_that_does_not_read_back_is_a_mismatch(): void
    {
        $this->sticky['1001'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L2'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: mismatch (block calls likhaaitech.com)')
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 1 ok, 1 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(1);

        foreach ($this->writes() as [, $path]) $this->assertStringEndsWith('/default_reply/content', $path, 'a mismatch is reported, never fixed by publishing');
    }

    /** Review fix 3: the first change of Botcake's published flag stops the whole run, so one bad write can't flip every page. */
    public function test_378_a_change_in_the_published_flag_stops_the_run_and_names_the_page(): void
    {
        $this->unpublishes['1001'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L2'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: mismatch (Botcake published changed from on to off)')
            ->expectsOutput('Stopped: Botcake\'s published flag changed at Shop L1; verify Shop L1 by hand. Resume with: --page="Shop L2"')
            ->expectsOutput('likha: 0 ok, 1 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(1);

        $this->assertSame(['1001'], $this->touched(), 'Shop L2 is not read or written');
        foreach ($this->writes() as [, $path]) $this->assertStringEndsWith('/default_reply/content', $path, 'never fixed by publishing');
    }

    /** Review fix 3: a page whose published flag can't be read first is not written. */
    public function test_378_a_page_whose_published_flag_cannot_be_read_is_failed_and_not_written(): void
    {
        $this->noPublishedRead['1001'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L2'], '--sleep-ms' => 0])
            ->expectsOutputToContain('Shop L1 [On]: likhaaitech.com -> incepxion.pro: failed (could not read whether the Default Reply is published')
            ->expectsOutput('Shop L2 [Off]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame([['POST', '/api/public_api/v1/pages/1002/default_reply/content']], $this->writes());
        $this->assertSame(self::OLD, $this->blocks['1001'][1]['cards'][0]['config']['url']);
    }

    /** Review minor: a 429 from Botcake stops the run and says where to resume. */
    public function test_378_a_429_from_botcake_stops_the_run_and_prints_where_to_resume(): void
    {
        $this->limited['1002'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: ok')
            ->expectsOutputToContain('Shop L2 [Off]: failed (')
            ->expectsOutput('Stopped: Botcake answered 429 (too many requests) at Shop L2. Resume with: --page="Shop L2" --page="Shop L3" --page="Shop L4" --page="Shop L5"')
            ->expectsOutput('likha: 1 ok, 0 mismatch, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame(['1001', '1002'], $this->touched(), 'no page after the 429 is called');
    }

    /** Review minor: --sleep-ms has a floor of 200 ms between pages. */
    public function test_378_the_sleep_between_pages_is_at_least_200_ms(): void
    {
        $t = microtime(true);
        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L3'], '--dry-run' => true, '--sleep-ms' => 0])->assertExitCode(0);

        $this->assertGreaterThanOrEqual(0.2, microtime(true) - $t);
    }

    /** 378b fix 1: a 429 on the read back after a write stops the run as a published change does: resume from the next page. */
    public function test_378b_a_429_after_the_write_resumes_from_the_next_page_and_asks_to_verify_the_page(): void
    {
        $this->after429['1001'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L2'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: likhaaitech.com -> incepxion.pro: mismatch (Botcake answered 429 on the read back)')
            ->expectsOutput('Stopped: Botcake answered 429 (too many requests) after the write at Shop L1; verify Shop L1 by hand. Resume with: --page="Shop L2"')
            ->expectsOutput('likha: 0 ok, 1 mismatch, 0 already, 0 skipped, 0 failed.')
            ->assertExitCode(1);

        $this->assertSame(['1001'], $this->touched(), 'Shop L2 is not called');
        $this->assertSame(self::NEW, $this->blocks['1001'][1]['cards'][0]['config']['url'], 'Shop L1 was written: it is not in the resume list');
    }

    /** 378b fix 2: an exception after a write stops the whole run and names the page. */
    public function test_378b_an_exception_after_the_write_stops_the_run_and_names_the_page(): void
    {
        $this->afterThrow['1001'] = true;

        $this->artisan('botcake:repoint-chat', ['--company' => 'likha', '--page' => ['Shop L1', 'Shop L2'], '--sleep-ms' => 0])
            ->expectsOutput('Shop L1 [On]: failed (RuntimeException)')
            ->expectsOutput('Stopped: an error after the write (RuntimeException) at Shop L1; verify Shop L1 by hand. Resume with: --page="Shop L2"')
            ->expectsOutput('likha: 0 ok, 0 mismatch, 0 already, 0 skipped, 1 failed.')
            ->assertExitCode(1);

        $this->assertSame(['1001'], $this->touched(), 'Shop L2 is not called');
    }
}
