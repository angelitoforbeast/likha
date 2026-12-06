<?php

namespace Tests\Feature\SiteRead;

use App\Services\SiteRead\NavRead;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 357, case 357.10: the nav comes from this site's rows at the time of the request (made-up rows here), only active
 * ones, 200 at most (201 → 503), without unsafe paths in any encoding, and without role checks, ids, keys, icons or
 * patterns. Nothing is written to the nav tables.
 */
class SiteReadNavTest extends SiteReadTestCase
{
    private function link(string $key, string $label, string $url, int $order, bool $active = true, ?string $section = 'Chat'): void
    {
        DB::table('nav_links')->insert(['key' => $key, 'label' => $label, 'route_url' => $url, 'icon' => 'fa-solid fa-ICON-MARK', 'active_pattern' => 'PATTERN-MARK*',
            'sort_order' => $order, 'is_active' => $active, 'section' => $section, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('nav_link_role_visibility')->delete();
        DB::table('nav_links')->delete();
    }

    #[DataProvider('sites')]
    public function test_357_10_the_live_active_rows_in_order_with_four_fields(string $site): void
    {
        $this->onSite($site);
        $this->link('KEY-MARK-1', 'Replies', '/chatbot/replies', 2);
        $this->link('KEY-MARK-2', 'Orders', '/encoder/summary', 1, true, null);
        $this->link('KEY-MARK-3', 'Hidden', '/hidden', 3, false);
        $r = $this->read('nav');
        foreach (['KEY-MARK', 'ICON-MARK', 'PATTERN-MARK', 'Hidden', '"id"', 'role', 'visible'] as $m) $this->assertStringNotContainsString($m, $r->getContent());
        $this->assertSame(['links' => [
            ['label' => 'Orders', 'path' => '/encoder/summary', 'section' => null, 'order' => 1],
            ['label' => 'Replies', 'path' => '/chatbot/replies', 'section' => 'Chat', 'order' => 2],
        ]], $this->okData($r));
        // A change to the rows shows on the next read (no saved list).
        DB::table('nav_links')->where('label', 'Orders')->update(['label' => 'Order Summary']);
        $this->assertSame('Order Summary', $this->okData($this->read('nav'))['links'][0]['label']);
    }

    #[DataProvider('sites')]
    public function test_357_10_two_hundred_links_pass_and_two_hundred_and_one_answer_503(string $site): void
    {
        $this->onSite($site);
        for ($i = 1; $i <= 200; $i++) $this->link('k' . $i, 'L' . $i, '/p' . $i, $i);
        $this->link('off', 'Off', '/off', 999, false);
        $this->assertCount(200, $this->okData($this->read('nav'))['links']);
        $this->link('k201', 'L201', '/p201', 201);
        $this->assertError($this->read('nav'), 503, 'unavailable');
    }

    #[DataProvider('sites')]
    public function test_357_10_unsafe_paths_are_left_out_and_only_counted_in_the_log(string $site): void
    {
        $this->onSite($site);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logs) { $logs[] = $m->message . json_encode($m->context); });
        $unsafe = ['https://evil.test/x', 'javascript:alert(1)', '//evil.test/x', '///evil.test', 'chatbot', '', '/user@evil.test', '/a\\b', "/a\x00b", "/a\nb",
            '/a?x=1', '/a#frag', '/./a', '/a/../b', '/a/..', '/.', '/%2F%2Fevil.test', '/%252F%252Fevil.test', '/%2e%2e/admin', '/%252e%252e/admin',
            '/%5Cevil', '/%3Fx', '/%23x', '/%3Ax', '/%40evil', '/%0Aa', '/%25250Aa', '/a/%2e', '/%25252525252F', '/x:y', "/\u{0085}a", "/a\x7f"];
        foreach ($unsafe as $i => $path) $this->link('u' . $i, 'U' . $i, $path, $i + 10);
        $this->link('ok1', 'Encoded space', '/chat/a%20b', 1);
        $this->link('ok2', 'Plain', '/chatbot', 2);
        $this->link('ok3', 'Dots in names', '/a.b/c..d/.e', 3);
        $links = $this->okData($this->read('nav'))['links'];
        $this->assertSame(['/chat/a%20b', '/chatbot', '/a.b/c..d/.e'], array_column($links, 'path'));
        $all = implode("\n", $logs);
        $this->assertStringContainsString('"count":' . count($unsafe), $all);
        $this->assertStringNotContainsString('evil', $all);
        foreach ($unsafe as $p) $this->assertFalse(NavRead::safe($p), json_encode($p));
    }

    #[DataProvider('sites')]
    public function test_357_10_a_site_without_the_section_column_answers_null(string $site): void
    {
        $this->onSite($site);
        $this->link('a', 'A', '/a', 1);
        Schema::table('nav_links', fn ($t) => $t->dropColumn('section'));
        $this->assertSame([['label' => 'A', 'path' => '/a', 'section' => null, 'order' => 1]], $this->okData($this->read('nav'))['links']);
    }

    #[DataProvider('sites')]
    public function test_357_10_nothing_is_written_to_the_nav_tables_and_parameters_are_refused(string $site): void
    {
        $this->onSite($site);
        $this->link('a', 'A', '/a', 1);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->read('nav')->assertOk();
        foreach (DB::getQueryLog() as $q) $this->assertMatchesRegularExpression('/^(select|pragma)/i', ltrim($q['query']), $q['query']);
        $this->assertError($this->read('nav', 'role=CEO'), 422, 'filters');
    }
}
