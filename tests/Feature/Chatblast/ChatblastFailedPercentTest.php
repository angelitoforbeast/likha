<?php

namespace Tests\Feature\Chatblast;

use App\Services\ChatblastNeedsSetup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/**
 * Spec 330: ang sent, failed at porsiyento ng bawat page sa huling 24 oras at 3 araw, ang status na nagsasabi kung alin ang
 * aayusin ngayon, ang pangunahing error, at ang bigat sa database ng pagbuo nito. Gawa-gawa ang lahat ng pangalan at sagot.
 */
class ChatblastFailedPercentTest extends ChatblastTestCase
{
    private const FLOW_REASON = 'The flow was not sent (HTTP 200)';
    private const E551 = '{"success":false,"message":"(#551) This person isn\'t available right now."}';
    private const OTHER = '{"success":false,"message":"Something else"}';

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 12:00:00');
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    /** $times na row ng page, ginawa noong $at; ang sent ay may sent_at at ang lahat ay may updated_at na pareho rito. */
    private function rows(string $page, string $status, int $times, $at, array $more = []): void
    {
        $at = (string) $at;
        $steps = $more['steps'] ?? null;
        $more['steps'] = is_array($steps) ? json_encode($steps) : $steps;
        $rows = [];
        for ($i = 0; $i < $times; $i++) {
            $rows[] = array_merge(['page_name' => $page, 'waybill' => 'JT' . (++$this->n), 'kind' => 'in_transit', 'status' => $status, 'reason' => null,
                'is_test' => false, 'created_at' => $at, 'updated_at' => $at, 'sent_at' => $status === 'sent' ? $at : null], $more);
        }
        foreach (array_chunk($rows, 50) as $part) DB::table('botcake_messages')->insert($part);
    }

    /** $times na bagsak sa flow step na may ganitong sagot. */
    private function failed(string $page, int $times, $at, mixed $answer = self::OTHER, array $more = []): void
    {
        $this->rows($page, 'failed', $times, $at, $more + ['reason' => self::FLOW_REASON, 'steps' => [
            ['step' => 'write', 'http' => 200, 'response' => '{"success":true}'], ['step' => 'flow', 'http' => 200, 'response' => $answer]]]);
    }

    private function service(): ChatblastNeedsSetup
    {
        return app(ChatblastNeedsSetup::class);
    }

    private function box(): ?array
    {
        return $this->service()->screen()['box'];
    }

    /** Ang mga page ng "Send failed" ayon sa pangalan. */
    private function pages(): array
    {
        return array_column($this->box()['pages'] ?? [], null, 'page');
    }

    /** @return array<string, string> page => status */
    private function statuses(): array
    {
        return array_column($this->box()['pages'] ?? [], 'status', 'page');
    }

    /** Ang HTML ng box sa screen, o null kapag walang box. */
    private function section(string $url): ?string
    {
        $html = $this->get($url)->assertOk()->getContent();

        return preg_match('~<section id="needs-setup".*?</section>~s', $html, $m) ? $m[0] : null;
    }

    /** Ang text ng HTML na nakikita ng tao. */
    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    /** Ang mga query habang tumatakbo ang $run. @return array<int, \Illuminate\Database\Events\QueryExecuted> */
    private function queries(callable $run): array
    {
        $on = true;
        $seen = [];
        DB::listen(function ($q) use (&$on, &$seen) { if ($on) $seen[] = $q; });
        $run();
        $on = false;

        return $seen;
    }

    // S-330.1 Numbers

    public function test_S_330_1_1_the_24_hour_and_3_day_lines_count_sent_failed_unreachable_unknown_and_field_mismatch(): void
    {
        $this->rows('Page Alpha', 'sent', 2, now()->subHours(2));
        $this->failed('Page Alpha', 12, now()->subHours(2));
        $this->rows('Page Alpha', 'field_mismatch', 2, now()->subHours(3), ['reason' => 'The field holds a different text in the read-back; not sent']);
        $this->rows('Page Alpha', 'sent', 16, now()->subHours(30));
        $this->failed('Page Alpha', 34, now()->subHours(30));

        $this->rows('Page Beta', 'sent', 3, now()->subHours(2));
        $this->failed('Page Beta', 3, now()->subHours(2));
        $this->failed('Page Beta', 4, now()->subHours(2), self::E551);
        $this->rows('Page Beta', 'unknown', 2, now()->subHours(2), ['reason' => 'Not sure it was sent (send_flow was called) (HTTP 500)']);
        $this->rows('Page Beta', 'sent', 1200, now()->subHours(40));
        $this->failed('Page Beta', 400, now()->subHours(40));

        $pages = $this->pages();
        $this->assertSame(['24 h: 14 of 16 failed (87.5%) · 2 sent', '3 days: 48 of 66 failed (72.7%) · 18 sent'], $pages['Page Alpha']['lines']);
        $this->assertSame(["24 h: 3 of 12 failed (25.0%) · 3 sent · 4 can't be reached · 2 not confirmed",
            "3 days: 403 of 1,612 failed (25.0%) · 1,203 sent · 4 can't be reached · 2 not confirmed"], $pages['Page Beta']['lines']);
    }

    public function test_S_330_1_2_test_rows_and_rows_never_tried_are_out_broadcasts_are_in_and_spellings_of_a_page_are_one(): void
    {
        $this->failed('Page Alpha', 3, now()->subHours(2));
        $this->rows('PAGE  ALPHA ', 'sent', 2, now()->subHours(2));
        $this->rows('page alpha', 'field_mismatch', 1, now()->subHours(2));
        // Ang broadcast ay binibilang gaya ng ibang mensahe ng page (walang filter sa kind).
        $this->failed('Page Alpha', 1, now()->subHours(2), self::OTHER, ['kind' => 'broadcast', 'waybill' => 'BROADCAST']);
        $this->rows('Page Alpha', 'sent', 1, now()->subHours(2), ['kind' => 'broadcast', 'waybill' => 'BROADCAST']);
        // Ang test at ang hindi kailanman sinubukan: wala sa alinmang bilang.
        $this->failed('Page Alpha', 9, now()->subHours(2), self::OTHER, ['is_test' => true]);
        $this->rows('Page Alpha', 'sent', 9, now()->subHours(2), ['is_test' => true]);
        foreach (['skipped', 'ready', 'queued', 'sending', 'no_psid', 'cancelled', 'no_config'] as $status) {
            $this->rows('Page Alpha', $status, 5, now()->subHours(2), ['reason' => $status === 'no_config' ? 'missing token' : null]);
        }

        $box = $this->box();
        $this->assertCount(1, $box['pages'], 'one page, whatever its spelling');
        $this->assertSame(['24 h: 5 of 8 failed (62.5%) · 3 sent', '3 days: 5 of 8 failed (62.5%) · 3 sent'], $box['pages'][0]['lines']);
        $this->assertSame([['Page Alpha', 'Not set up in page-settings', 5]], array_map(fn ($r) => [$r['page'], $r['group'], $r['count']], $box['setup']));
    }

    public function test_S_330_1_3_the_time_limits_no_tries_and_the_rounding(): void
    {
        $this->failed('Page Alpha', 1, now()->subHours(24));
        $this->failed('Page Alpha', 1, now()->subHours(24)->subSecond());
        $this->rows('Page Alpha', 'sent', 1, now()->subHours(24));
        $this->rows('Page Alpha', 'sent', 1, now()->subHours(24)->subSecond());
        $this->failed('Page Alpha', 1, now()->subDays(3));
        $this->failed('Page Alpha', 1, now()->subDays(3)->subSecond());
        $this->rows('Page Alpha', 'sent', 1, now()->subDays(3));
        $this->rows('Page Alpha', 'sent', 1, now()->subDays(3)->subSecond());
        $this->failed('Page Beta', 2, now()->subHours(30));

        $pages = $this->pages();
        $this->assertSame(['24 h: 1 of 2 failed (50.0%) · 1 sent', '3 days: 3 of 6 failed (50.0%) · 3 sent'], $pages['Page Alpha']['lines']);
        $this->assertSame(['24 h: 0 of 0 failed (no tries) · 0 sent', '3 days: 2 of 2 failed (100%) · 0 sent'], $pages['Page Beta']['lines']);

        foreach ([
            [0, 0, 'no tries'], [0, 7, '0%'], [1, 2000, '<0.1%'], [1, 1001, '<0.1%'], [1, 1000, '0.1%'], [10, 101, '9.9%'], [1, 10, '10.0%'],
            [48, 66, '72.7%'], [9994, 10000, '99.9%'], [9996, 10000, '99.9%'], [99999, 100000, '99.9%'], [5, 5, '100%'],
        ] as [$failed, $tries, $shown]) {
            $this->assertSame($shown, ChatblastNeedsSetup::percent($failed, $tries), "$failed of $tries");
        }
    }

    public function test_S_330_1_3_the_limits_are_the_same_in_the_database_and_in_php_when_now_has_microseconds(): void
    {
        $this->travelTo('2026-11-30 12:00:00.750000');
        foreach (['2026-11-29 12:00:00', '2026-11-27 12:00:00'] as $at) {
            $this->rows('Page Alpha', 'sent', 1, $at);
            $this->failed('Page Alpha', 1, $at);
        }

        $this->assertSame(['24 h: 1 of 2 failed (50.0%) · 1 sent', '3 days: 2 of 4 failed (50.0%) · 2 sent'], $this->pages()['Page Alpha']['lines']);
    }

    public function test_S_330_1_4_an_unreachable_customer_is_a_try_with_its_own_count_and_never_a_failure(): void
    {
        $this->failed('Page Alpha', 2, now()->subHours(2));
        $this->rows('Page Alpha', 'sent', 1, now()->subHours(2));
        $this->failed('Page Alpha', 1, now()->subHours(2), '{"success":false,"message":"(#100) No matching user found"}');
        $this->rows('Page Alpha', 'failed', 1, now()->subHours(2), ['reason' => 'The custom field was not written (HTTP 400)',
            'steps' => [['step' => 'write', 'http' => 400, 'response' => ['success' => false, 'message' => '(#551) not available']]]]);
        // Puro hindi maabot: walang page na ipapaayos.
        $this->failed('Page Beta', 8, now()->subMinutes(5), self::E551);

        $pages = $this->pages();
        $this->assertSame(['Page Alpha'], array_keys($pages));
        $this->assertSame("24 h: 2 of 5 failed (40.0%) · 1 sent · 2 can't be reached", $pages['Page Alpha']['lines'][0]);
        $this->assertSame([['page' => 'Page Beta', 'count' => 8], ['page' => 'Page Alpha', 'count' => 2]], $this->service()->screen()['unreachable']);
    }

    public function test_S_330_1_5_a_percentage_just_under_the_limit_never_shows_as_10(): void
    {
        foreach ([[994, 10000, '9.9%'], [995, 10000, '9.9%'], [999, 10000, '9.9%'], [99999, 1000000, '9.9%'], [1000, 10000, '10.0%'], [3, 30, '10.0%'],
            [7, 70, '10.0%'], [1001, 10000, '10.0%'], [1005, 10000, '10.1%']] as [$failed, $tries, $shown]) {
            $this->assertSame($shown, ChatblastNeedsSetup::percent($failed, $tries), "$failed of $tries");
            $this->assertSame($failed / $tries >= ChatblastNeedsSetup::FAIL_RATE, (float) $shown >= 10.0, "$failed of $tries: 10.0% or more only at the limit");
        }

        // 51 sa 511 = 9.98%: hindi Fix now, kaya hindi 10.0%.
        $this->rows('Page Alpha', 'sent', 460, now()->subHours(2));
        $this->failed('Page Alpha', 51, now()->subHours(3));
        $this->failed('Page Alpha', 40, now()->subHours(30));
        $this->assertSame(['Watch', '24 h: 51 of 511 failed (9.9%) · 460 sent'], [$this->pages()['Page Alpha']['status'], $this->pages()['Page Alpha']['lines'][0]]);
    }

    // S-330.2 Status

    public function test_S_330_2_1_one_page_for_each_status_and_each_limit_at_its_edge(): void
    {
        $this->assertSame([5, 0.10], [ChatblastNeedsSetup::MIN_TRIES, ChatblastNeedsSetup::FAIL_RATE]);

        $this->failed('Tries 5', 5, now()->subHours(2));
        $this->failed('Tries 4', 4, now()->subHours(2));
        // 10 sa 100 = 10%; 10 sa 101 = 9.9% (nakalista dahil sa 3 araw).
        $this->rows('Rate 10', 'sent', 90, now()->subHours(2));
        $this->failed('Rate 10', 10, now()->subHours(3));
        $this->rows('Rate 9.9', 'sent', 91, now()->subHours(2));
        $this->failed('Rate 9.9', 10, now()->subHours(3));
        $this->failed('Rate 9.9', 10, now()->subHours(30));
        // Bagsak lahat sa huling oras, 5 at 4 na subok, mababa sa 10% ang 24 oras. Ang eksaktong isang oras ay kasama.
        $this->rows('Hour 5', 'sent', 95, now()->subHours(2));
        $this->failed('Hour 5', 4, now()->subMinutes(10));
        $this->failed('Hour 5', 1, now()->subHour());
        $this->rows('Hour 4', 'sent', 95, now()->subHours(2));
        $this->failed('Hour 4', 4, now()->subMinutes(10));
        $this->failed('Hour 4', 1, now()->subHour()->subSecond());
        // Walang bagsak sa 24 oras.
        $this->failed('Quiet, no send', 3, now()->subHours(30));
        $this->rows('Quiet, sent before', 'sent', 3, now()->subHours(31));
        $this->failed('Quiet, sent before', 3, now()->subHours(30));
        $this->failed('Back', 3, now()->subHours(30));
        $this->rows('Back', 'sent', 1, now()->subHours(20));
        // Parehong segundo: hindi "pagkatapos".
        $this->failed('Same second', 3, now()->subHours(30));
        $this->rows('Same second', 'sent', 1, now()->subHours(30));
        $this->failed('One second later', 3, now()->subHours(30));
        $this->rows('One second later', 'sent', 1, now()->subHours(30)->addSecond());
        // Ginawa 30 oras na ang nakaraan pero 1 oras pa lang nang huling bumagsak: ang sent 2 oras ang nakaraan ay bago nito.
        $this->failed('Failed again', 3, now()->subHours(30), self::OTHER, ['updated_at' => now()->subHour()->toDateTimeString()]);
        $this->rows('Failed again', 'sent', 1, now()->subHours(2));

        $this->assertEquals([
            'Tries 5' => 'Fix now', 'Tries 4' => 'Not enough data', 'Rate 10' => 'Fix now', 'Rate 9.9' => 'Watch', 'Hour 5' => 'Fix now', 'Hour 4' => 'Watch',
            'Quiet, no send' => 'Not enough data', 'Quiet, sent before' => 'Not enough data', 'Back' => 'Recovered',
            'Same second' => 'Not enough data', 'One second later' => 'Recovered', 'Failed again' => 'Not enough data',
        ], $this->statuses());
        $this->assertSame(['Fix now' => 3, 'Not enough data' => 5, 'Watch' => 2, 'Recovered' => 2], $this->box()['counts']);
    }

    public function test_S_330_2_2_an_invalid_token_or_5_of_5_in_the_last_hour_is_fix_now(): void
    {
        $this->rows('Page Token', 'sent', 200, now()->subHours(51));
        $this->rows('Page Token', 'failed', 1, now()->subHours(50), ['reason' => 'Token invalid (HTTP 401); fix the token on /page-settings']);
        $this->rows('Page Stopped', 'failed', 1, now()->subHours(50), ['reason' => 'Stopped: token invalid']);
        $this->rows('Page Hour', 'sent', 95, now()->subHours(2));
        $this->failed('Page Hour', 5, now()->subMinutes(10));
        // Isang hindi maabot sa huling oras: hindi na "lahat ay bagsak".
        $this->rows('Page Mixed', 'sent', 95, now()->subHours(2));
        $this->failed('Page Mixed', 5, now()->subMinutes(10));
        $this->failed('Page Mixed', 1, now()->subMinutes(9), self::E551);

        $this->assertEquals(['Page Token' => 'Fix now', 'Page Stopped' => 'Fix now', 'Page Hour' => 'Fix now'], $this->statuses());
        $this->assertSame('24 h: 5 of 100 failed (5.0%) · 95 sent', $this->pages()['Page Hour']['lines'][0]);
    }

    public function test_S_330_2_3_a_page_that_sends_again_is_recovered_and_one_send_does_not_hide_a_page_that_still_fails(): void
    {
        $this->rows('Page Back', 'sent', 60, now()->subHours(40));
        $this->failed('Page Back', 36, now()->subHours(30));
        $this->rows('Page Back', 'sent', 4, now()->subHours(2));
        $this->failed('Page Down', 14, now()->subHours(3));
        $this->rows('Page Down', 'sent', 1, now()->subHours(4));
        $this->rows('Page Down', 'sent', 1, now()->subHour());

        $pages = $this->pages();
        $this->assertSame(['Recovered', '24 h: 0 of 4 failed (0%) · 4 sent', '3 days: 36 of 100 failed (36.0%) · 64 sent'],
            [$pages['Page Back']['status'], ...$pages['Page Back']['lines']]);
        $this->assertSame(['Fix now', '24 h: 14 of 16 failed (87.5%) · 2 sent'], [$pages['Page Down']['status'], $pages['Page Down']['lines'][0]]);
        $this->assertSame(['2026-11-30 09:00', '2026-11-30 11:00'], [$pages['Page Down']['last_failed'], $pages['Page Down']['last_sent']]);
    }

    public function test_S_330_2_4_unreachable_customers_or_unknown_results_never_make_a_page_recovered(): void
    {
        foreach (['Few' => 2, 'Many' => 20] as $name => $times) {
            $this->failed("$name unreachable", 5, now()->subHours(30));
            $this->failed("$name unreachable", $times, now()->subHours(2), self::E551);
            $this->failed("$name unknown", 5, now()->subHours(30));
            $this->rows("$name unknown", 'unknown', $times, now()->subHours(2));
        }

        $this->assertEquals(array_fill_keys(['Few unreachable', 'Few unknown', 'Many unreachable', 'Many unknown'], 'Not enough data'), $this->statuses());
        $this->assertSame('none in 3 days', $this->pages()['Many unknown']['last_sent']);
        $this->assertSame('2026-11-29 06:00', $this->pages()['Many unreachable']['last_failed'], 'an unreachable customer is not a failure');
    }

    public function test_S_330_2_5_ten_percent_in_24_hours_is_fix_now_even_below_ten_percent_in_3_days(): void
    {
        $this->rows('Page New', 'sent', 500, now()->subHours(40));
        $this->rows('Page New', 'sent', 9, now()->subHours(2));
        $this->failed('Page New', 1, now()->subHours(3));
        $this->rows('Page Fine', 'sent', 500, now()->subHours(40));
        $this->rows('Page Fine', 'sent', 10, now()->subHours(2));
        $this->failed('Page Fine', 1, now()->subHours(3));

        $this->assertSame([], $this->service()->list(), 'the list stays as before');
        $this->assertSame(['Page New' => 'Fix now'], $this->statuses());
        $this->assertSame(['24 h: 1 of 10 failed (10.0%) · 9 sent', '3 days: 1 of 510 failed (0.2%) · 509 sent'], $this->pages()['Page New']['lines']);
    }

    /** Pumasa na ito sa 30efeeca: ang list(), unreachable() at JSON ay hindi nagbago. */
    public function test_S_330_2_6_the_list_the_unreachable_pages_and_the_json_are_unchanged(): void
    {
        $this->rows('Page Alpha', 'sent', 18, now()->subHours(30));
        $this->failed('Page Alpha', 40, now()->subHours(30));
        $this->rows('PAGE ALPHA', 'field_mismatch', 8, now()->subHours(4), ['reason' => 'The field holds a different text in the read-back; not sent']);
        $this->rows('Page Alpha', 'failed', 2, now()->subHours(5), ['reason' => 'Error: something made up']);
        $this->failed('Page Alpha', 3, now()->subHours(5), self::E551);
        $this->rows('Page Alpha', 'no_config', 4, now()->subHours(2), ['reason' => 'Page not ready: needs a test send']);
        $this->rows('Page Token', 'sent', 99, now()->subHours(9));
        $this->rows('Page Token', 'failed', 1, now()->subHours(9), ['reason' => 'Stopped: token invalid']);
        $this->rows('Page Hour', 'sent', 99, now()->subHours(9));
        $this->failed('Page Hour', 1, now()->subMinutes(30));
        $this->rows('Page Small', 'sent', 99, now()->subHours(9));
        $this->failed('Page Small', 1, now()->subHours(9));
        $this->failed('Page Gone', 6, now()->subMinutes(3), self::E551);
        // 10% ng 24 oras pero hindi ng 3 araw: wala sa list at sa JSON.
        $this->rows('Page New', 'sent', 500, now()->subHours(40));
        $this->failed('Page New', 5, now()->subHours(3));
        $this->rows('Page Setup', 'no_config', 7, now()->subHours(1), ['reason' => 'missing flow.shipping']);
        $this->rows('Page Setup', 'failed', 9, now()->subHours(80), ['reason' => 'Token invalid (HTTP 401)']);

        $list = [
            ['page' => 'Page Alpha', 'group' => 'Send failed', 'count' => 50, 'latest' => '2026-11-30 08:00'],
            ['page' => 'Page Setup', 'group' => 'Missing flow or message field', 'count' => 7, 'latest' => '2026-11-30 11:00'],
            ['page' => 'Page Alpha', 'group' => 'Needs a test send', 'count' => 4, 'latest' => '2026-11-30 10:00'],
            ['page' => 'Page Hour', 'group' => 'Send failed', 'count' => 1, 'latest' => '2026-11-30 11:30'],
            ['page' => 'Page Token', 'group' => 'Send failed', 'count' => 1, 'latest' => '2026-11-30 03:00'],
        ];
        $unreachable = [['page' => 'Page Gone', 'count' => 6], ['page' => 'Page Alpha', 'count' => 3]];
        $this->assertSame($list, $this->service()->list());
        $this->assertSame($unreachable, $this->service()->unreachable());
        $this->actingAs($this->user());
        $json = $this->getJson('/chatblast/needs-setup.json')->assertOk()->json();
        $this->assertSame(['window_days' => 3, 'pages' => 4, 'rows' => $list, 'unreachable' => $unreachable], $json);
    }

    private const TOKEN_REASON = 'Token invalid (HTTP 401); fix the token on /page-settings';

    public function test_S_330_2_7_an_invalid_token_is_fix_now_only_until_a_message_is_sent_after_its_newest_failure(): void
    {
        $token = fn (string $page, $at, array $more = []) => $this->rows($page, 'failed', 1, $at, $more + ['reason' => self::TOKEN_REASON]);
        $at = now()->subHours(30);
        $token('Sent a second later', $at);
        $this->rows('Sent a second later', 'sent', 1, $at->copy()->addSecond());
        $token('Same second', $at);
        $this->rows('Same second', 'sent', 1, $at);
        $token('Sent before', $at);
        $this->rows('Sent before', 'sent', 1, $at->copy()->subSecond());
        // Bumagsak ulit ang token pagkatapos ng huling naipadala: ang pinakabagong bagsak ang batayan, anuman ang ayos ng pagkagawa.
        $token('Failed again', now()->subHours(2));
        $token('Failed again', now()->subHours(40));
        $this->rows('Failed again', 'sent', 300, now()->subHours(3));
        // Mas naunang ginawa ang row pero ngayon lang bumagsak sa retry (updated_at).
        $token('Retried', now()->subHours(40), ['updated_at' => now()->subHour()->toDateTimeString()]);
        // ... kahit may mas bagong row na mas maagang bumagsak (ang created_at ang ayos ng basa).
        $token('Retried', now()->subHours(20));
        $this->rows('Retried', 'sent', 300, now()->subHours(3));
        $token('Never sent', now()->subHours(60));
        // Hindi ito naipadalang mensahe: ang hindi tiyak, at ang test.
        $token('Only unknown', now()->subHours(40));
        $this->rows('Only unknown', 'unknown', 9, now()->subHours(3));
        $this->rows('Only unknown', 'sent', 9, now()->subHours(3), ['is_test' => true]);
        // Naipadala noong nakaraang mensahe (mas maagang created_at) pagkatapos ng bagsak: ang sent_at ang batayan.
        $token('Sent late', now()->subHours(40));
        $this->rows('Sent late', 'sent', 1, now()->subHours(50), ['sent_at' => now()->subHours(3)->toDateTimeString()]);
        // Bumagsak ang token, naipadala, saka ibang error: hindi na dahil sa token.
        $token('Another error later', now()->subHours(60));
        $this->rows('Another error later', 'sent', 1, now()->subHours(50));
        $this->failed('Another error later', 1, now()->subHours(40));

        $this->assertEquals([
            'Sent a second later' => 'Recovered', 'Same second' => 'Fix now', 'Sent before' => 'Fix now', 'Failed again' => 'Fix now', 'Retried' => 'Fix now',
            'Never sent' => 'Fix now', 'Only unknown' => 'Fix now', 'Sent late' => 'Recovered', 'Another error later' => 'Not enough data',
        ], $this->statuses());
    }

    public function test_S_330_2_8_after_a_send_the_other_status_rules_apply_and_the_old_list_still_has_the_page(): void
    {
        $names = ['Rate', 'Hour', 'Few', 'Watched', 'Back', 'Quiet'];
        foreach ($names as $page) {
            $this->rows($page, 'failed', 1, now()->subHours(60), ['reason' => self::TOKEN_REASON]);
            $this->rows($page, 'sent', 200, now()->subHours(50));
        }
        $this->failed('Rate', 1, now()->subHours(3));
        $this->rows('Rate', 'sent', 9, now()->subHours(2));
        $this->rows('Hour', 'sent', 95, now()->subHours(2));
        $this->failed('Hour', 5, now()->subMinutes(10));
        $this->failed('Few', 1, now()->subHours(3));
        $this->failed('Watched', 1, now()->subHours(3));
        $this->rows('Watched', 'sent', 10, now()->subHours(2));
        $this->rows('Back', 'sent', 10, now()->subHours(2));
        $this->failed('Quiet', 1, now()->subHours(40));

        $this->assertEquals(['Rate' => 'Fix now', 'Hour' => 'Fix now', 'Few' => 'Not enough data', 'Watched' => 'Watch', 'Back' => 'Recovered', 'Quiet' => 'Not enough data'], $this->statuses());
        // Ang listahan at ang JSON ay may dating patakaran sa token: bawat page na may ganitong bagsak sa 3 araw.
        $this->assertEqualsCanonicalizing($names, array_column($this->service()->list(), 'page'));
        $this->actingAs($this->user());
        $this->assertEqualsCanonicalizing($names, array_column($this->getJson('/chatblast/needs-setup.json')->assertOk()->json('rows'), 'page'));
    }

    // S-330.3 Error

    private const HISTORY = 'Open History for this page to see the error.';

    public function test_S_330_3_1_each_error_gives_its_label_and_its_action_whatever_the_form_or_the_step_of_the_answer(): void
    {
        $blocked = ['Meta blocked the page from sending (#2022)', 'Check the page in Meta Business Support. Sending again does not fix it.'];
        $permission = ["The page's Facebook permission is missing (pages_utility_messaging)", "Check the page's Facebook permissions in Botcake. It may need to be reconnected."];
        $limit = ["Botcake's free message limit was reached", "Check the page's Botcake plan and the messages left. Ask before paying or upgrading."];
        $mismatch = ['The message field did not save the right text', "Check the message field in the page's settings, then test it."];
        $token = ['Token is invalid', "Fix the token in the page's settings, then test it."];
        $step = fn (string $name, mixed $answer, int $http = 200) => [['step' => $name, 'http' => $http, 'response' => $answer]];
        $m = fn (string $message) => ['success' => false, 'message' => $message];

        $cases = [
            'token' => ['failed', 'Token invalid: fix it on /page-settings (Test token) before sending', null, $token],
            'token stopped' => ['failed', 'Stopped: token invalid', null, $token],
            'token before the answer' => ['failed', 'Token invalid (HTTP 401); fix the token on /page-settings', $step('flow', $m('(#2022) blocked')), $token],
            '2022 in a string' => ['failed', self::FLOW_REASON, $step('flow', json_encode($m('(#2022) The page is blocked'))), $blocked],
            '2022 in an array' => ['failed', self::FLOW_REASON, $step('flow', $m('(#2022) The page is blocked')), $blocked],
            '2022 deep in an array' => ['failed', self::FLOW_REASON, $step('flow', ['error' => ['details' => ['(#2022) The page is blocked']]]), $blocked],
            '2022 in the write step' => ['failed', 'The custom field was not written (HTTP 400)', $step('write', $m('(#2022) blocked'), 400), $blocked],
            '2022 in the read step' => ['field_mismatch', 'The custom field could not be read (HTTP 400); not sent', $step('read', $m('(#2022) blocked'), 400), $blocked],
            '2022 in the reason' => ['failed', 'Error: (#2022) blocked', null, $blocked],
            '2022 before a permission' => ['failed', self::FLOW_REASON, $step('flow', $m('(#10) pages_utility_messaging (#2022)')), $blocked],
            'permission' => ['failed', self::FLOW_REASON, $step('flow', json_encode($m('(#10) needs pages_utility_messaging or limit of free messages'))), $permission],
            'permission in the write step' => ['failed', 'The custom field was not written (HTTP 403)', $step('write', $m('needs pages_utility_messaging')), $permission],
            'limit' => ['failed', self::FLOW_REASON, $step('flow', json_encode($m('You reached the limit of free messages (#613)'))), $limit],
            'limit in capitals' => ['failed', self::FLOW_REASON, $step('flow', $m('LIMIT OF Free Messages')), $limit],
            'another number' => ['failed', self::FLOW_REASON, $step('flow', json_encode($m('(#368) Temporarily blocked'))), ['Meta error (#368)', self::HISTORY]],
            'another number, read step' => ['field_mismatch', 'The custom field could not be read (HTTP 400); not sent', $step('read', $m('(#190) Made up'), 400), ['Meta error (#190)', self::HISTORY]],
            'six digits' => ['failed', self::FLOW_REASON, $step('flow', $m('(#123456) Made up')), ['Meta error (#123456)', self::HISTORY]],
            'field_mismatch' => ['field_mismatch', 'The field holds a different text in the read-back; not sent', $step('read', '{"success":true,"data":[]}'), $mismatch],
            'field_mismatch without steps' => ['field_mismatch', 'Field 7701 is missing in the read-back; not sent', null, $mismatch],
            'anything else' => ['failed', self::FLOW_REASON, $step('flow', self::OTHER), ['Other send error', self::HISTORY]],
            'no answer and no reason' => ['failed', null, null, ['Other send error', self::HISTORY]],
            'steps that are not a list' => ['failed', self::FLOW_REASON, '"(#2022)"', ['Other send error', self::HISTORY]],
        ];
        foreach ($cases as $page => [$status, $reason, $steps]) {
            $this->rows($page, $status, 5, now()->subHours(2), ['reason' => $reason, 'steps' => $steps]);
        }

        $pages = $this->pages();
        foreach ($cases as $page => [, , , $expected]) {
            $this->assertSame($expected, [$pages[$page]['error'], $pages[$page]['action']], $page);
        }
    }

    public function test_S_330_3_2_the_most_common_error_of_24_hours_wins_then_the_3_days_and_a_tie_goes_to_the_newest(): void
    {
        // 24 oras muna, kahit mas marami ang iba sa 3 araw.
        $this->failed('Common', 30, now()->subHours(30), '{"message":"(#368) a"}');
        $this->failed('Common', 3, now()->subHours(5), '{"message":"(#2022) b"}');
        $this->failed('Common', 2, now()->subHours(1), '{"message":"(#10) c"}');
        // Tabla: ang pinakabago, kahit ito ang unang ginawa.
        $this->failed('Tie', 3, now()->subHours(6), '{"message":"(#10) a"}', ['updated_at' => now()->subHour()->toDateTimeString()]);
        $this->failed('Tie', 3, now()->subHours(5), '{"message":"(#11) b"}');
        // Walang bagsak sa 24 oras: ang 3 araw.
        $this->failed('Back', 2, now()->subHours(30), '{"message":"(#2022) a"}');
        $this->failed('Back', 1, now()->subHours(29), '{"message":"(#10) b"}');
        $this->rows('Back', 'sent', 6, now()->subHours(2));
        $this->failed('Tie in 3 days', 2, now()->subHours(40), '{"message":"(#10) a"}');
        $this->failed('Tie in 3 days', 2, now()->subHours(30), '{"message":"(#11) b"}');

        $pages = $this->pages();
        $this->assertSame('Meta blocked the page from sending (#2022)', $pages['Common']['error']);
        $this->assertSame('Meta error (#10)', $pages['Tie']['error']);
        $this->assertSame(['Recovered', 'Meta blocked the page from sending (#2022)', null],
            [$pages['Back']['status'], $pages['Back']['error'], $pages['Back']['action']]);
        $this->assertSame('Meta error (#11)', $pages['Tie in 3 days']['error']);

        $this->actingAs($this->user());
        $box = $this->text($this->section('/chatblast'));
        $recovered = mb_substr($box, mb_strpos($box, 'Recovered (1)'));
        $this->assertStringContainsString('Meta blocked the page from sending (#2022). The page is sending again.', $recovered);
        $this->assertStringNotContainsString('Check the page in Meta Business Support', $recovered);
    }

    public function test_S_330_3_4_the_token_is_the_main_error_while_it_makes_the_page_fix_now(): void
    {
        $blocked = '{"message":"(#2022) a"}';
        $seed = function (string $page, $tokenAt, $sentAt) use ($blocked) {
            $this->rows($page, 'failed', 1, $tokenAt, ['reason' => self::TOKEN_REASON]);
            $this->rows($page, 'sent', 2, $sentAt);
            $this->failed($page, 14, now()->subHours(5), $blocked);
        };
        // Mas marami ang ibang error, at sa 24 oras pa; Fix now rin sana ang page dahil dito.
        $seed('Token newest', now()->subHours(4), now()->subHours(6));
        $seed('Token in 3 days', now()->subHours(50), now()->subHours(60));
        // May naipadala na pagkatapos ng token: ang karaniwang patakaran.
        $seed('Token fixed', now()->subHours(50), now()->subHours(6));
        // Ang karaniwang patakaran ay puwede pa ring pumili ng token, pero walang gagawin ang Recovered.
        $this->rows('Token back', 'failed', 1, now()->subHours(50), ['reason' => self::TOKEN_REASON]);
        $this->rows('Token back', 'sent', 9, now()->subHours(2));

        $shown = array_map(fn ($p) => [$p['status'], $p['error'], $p['action']], $this->pages());
        $token = ['Fix now', 'Token is invalid', "Fix the token in the page's settings, then test it."];
        $this->assertEquals([
            'Token newest' => $token, 'Token in 3 days' => $token,
            'Token fixed' => ['Fix now', 'Meta blocked the page from sending (#2022)', 'Check the page in Meta Business Support. Sending again does not fix it.'],
            'Token back' => ['Recovered', 'Token is invalid', null],
        ], $shown);
    }

    public function test_S_330_3_3_nothing_of_the_stored_answer_reaches_the_screen(): void
    {
        $secrets = ['Juana Sample', 'PSID555000111', 'EAAmadeUpToken99', 'https://made-up.example/x?access_token=EAAmadeUp', '<script>made_up()</script>', '1234567890123', '4242424'];
        $answer = ['success' => false, 'message' => '(#1234567890123) ' . implode(' ', $secrets) . ' (#4242424)'];
        $this->failed('Long number', 6, now()->subHours(2), $answer);
        $this->failed('Known code', 6, now()->subHours(2), json_encode(['message' => '(#368) ' . implode(' ', $secrets)]));
        $this->rows('In the reason', 'failed', 6, now()->subHours(2), ['reason' => 'Error: ' . implode(' ', array_slice($secrets, 0, 5))]);
        // Ang matagumpay na read-back ay laman ng field ng customer, hindi error (buo man o naputol sa 1,500).
        $this->rows('Read-back', 'field_mismatch', 6, now()->subHours(2), ['reason' => 'The field holds a different text in the read-back; not sent', 'steps' => [
            ['step' => 'write', 'http' => 200, 'request' => ['data' => [['value' => '(#2022) Juana Sample']]], 'response' => '{"success":true}'],
            ['step' => 'read', 'http' => 200, 'response' => ['data' => [['value' => 'Order (#777) of Juana Sample']], 'success' => true]]]]);
        $this->rows('Cut read-back', 'field_mismatch', 6, now()->subHours(2), ['reason' => 'The field holds a different text in the read-back; not sent', 'steps' => [
            ['step' => 'read', 'http' => 200, 'response' => '{"data":[{"value":"Order (#777) of Juana Sample…']]]);
        $this->failed('<b>Bold</b> Page', 6, now()->subHours(2));

        $pages = $this->pages();
        $this->assertSame('Other send error', $pages['Long number']['error']);
        $this->assertSame('Meta error (#368)', $pages['Known code']['error']);
        $this->assertSame('Other send error', $pages['In the reason']['error']);
        $this->assertSame('The message field did not save the right text', $pages['Read-back']['error']);
        $this->assertSame('The message field did not save the right text', $pages['Cut read-back']['error']);

        $this->actingAs($this->user());
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $box = $this->section($url);
            foreach ([...$secrets, 'made_up', '(#777)', 'Juana', 'EAA'] as $secret) $this->assertStringNotContainsString($secret, $box, $url);
            $this->assertStringNotContainsString('<b>Bold</b>', $box);
            $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; Page', $box);
        }
        $this->assertStringNotContainsString('EAA', json_encode($this->service()->screen()));
    }

    // S-330.4 Screen

    public function test_S_330_4_1_the_box_is_closed_with_the_new_heading_and_red_only_when_a_page_needs_a_fix(): void
    {
        $this->actingAs($this->user());
        $this->failed('Page Back', 5, now()->subHours(30));
        $this->rows('Page Back', 'sent', 5, now()->subHours(2));
        foreach (['Page One', 'Page Two'] as $page) $this->rows($page, 'no_config', 3, now()->subHours(2), ['reason' => 'missing flow.shipping']);

        $check = function (string $heading, bool $red) {
            foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
                $box = $this->section($url);
                $this->assertNotNull($box, $url);
                $this->assertSame(1, preg_match('~<button id="needs-setup-toggle" type="button" aria-expanded="false" aria-controls="needs-setup-body".*?</button>~s', $box, $m), $url);
                $this->assertSame('▸ ' . $heading, $this->text($m[0]), $url);
                $this->assertStringContainsString('<div id="needs-setup-body" hidden', $box);
                $this->assertSame(0, preg_match('~<details[^>]*\sopen~', $box), 'every list inside starts closed');
                $this->assertSame($red, str_contains($box, 'red-'), $url . ': red');
                $this->assertSame($red, str_contains($box, 'role="alert"'), $url . ': alert');
            }
        };
        $check('Chatblast problems: no page to fix now 1 recovered · 2 not set up', false);

        // Isa na aayusin, na hindi rin naka-setup: binibilang sa dalawa.
        $this->failed('page  one', 5, now()->subHours(2));
        $this->travel(61)->seconds();
        $check('Chatblast problems: 1 page to fix 1 recovered · 2 not set up', true);

        $this->failed('Page Down', 5, now()->subHours(2));
        $this->failed('Page Few', 1, now()->subHours(2));
        foreach (['Watch One', 'Watch Two'] as $page) {
            $this->failed($page, 20, now()->subHours(40));
            $this->failed($page, 1, now()->subHours(2));
            $this->rows($page, 'sent', 20, now()->subHours(2));
        }
        $this->rows('Page Two', 'no_config', 3, now()->subHours(2), ['reason' => 'Page not ready: needs a test send']);
        $this->travel(61)->seconds();
        $check('Chatblast problems: 2 pages to fix 1 not enough data · 2 to watch · 1 recovered · 2 not set up', true);

        $box = $this->box();
        $this->assertCount(3, $box['setup'], 'three lines');
        $this->assertSame(2, $box['setup_pages'], 'two pages');
    }

    public function test_S_330_4_2_the_order_the_folded_lists_the_links_the_times_and_the_new_text(): void
    {
        // Fix now: 100% muna; sa magkaparehong 50%, mas maraming bagsak sa 24 oras, saka sa 3 araw, saka pangalan.
        $fix = function (string $page, int $failed, int $sent, int $old = 0) {
            $this->failed($page, $failed, now()->subHours(2));
            if ($sent) $this->rows($page, 'sent', $sent, now()->subHours(3));
            if ($old) $this->failed($page, $old, now()->subHours(50));
        };
        $fix('Fix E', 5, 5);
        $fix('Fix D', 5, 5);
        $fix('Fix C', 5, 5, 4);
        $fix('Fix B', 6, 6);
        $fix('Fix A100', 5, 0);
        // Ang invalid na token na walang subok sa 24 oras: huli sa Fix now, kahit mas marami ang bagsak sa 3 araw.
        $this->rows('Fix Z token', 'failed', 90, now()->subHours(50), ['reason' => 'Token invalid (HTTP 401); fix the token on /page-settings']);
        $this->failed('Few', 2, now()->subHours(2));
        $fix('Watched', 1, 20, 30);
        $this->failed('Back again', 5, now()->subHours(50));
        $this->rows('Back again', 'sent', 5, now()->subHours(1));
        $this->rows('Not ready', 'no_config', 1234, now()->subHours(6), ['reason' => 'Page not ready: needs a test send']);

        $this->assertSame(['Fix A100', 'Fix B', 'Fix C', 'Fix D', 'Fix E', 'Fix Z token', 'Few', 'Watched', 'Back again'], array_column($this->box()['pages'], 'page'));

        $this->actingAs($this->user());
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $html = $this->section($url);
            $this->assertNotNull($html, $url);
            $at = -1;
            foreach (['id="needs-setup-toggle"', 'id="needs-setup-body"', 'Messages created in the last 3 days.', 'Fix A100', 'Fix Z token', '>Few<', 'Watched',
                '<details', 'Recovered (1)', 'Back again', '<details', 'Not set up (1)', 'Not ready'] as $next) {
                $found = strpos($html, $next, $at + 1);
                $this->assertNotFalse($found, "$next, in order");
                $at = $found;
            }
            $text = $this->text($html);
            $this->assertStringContainsString('Messages created in the last 3 days. The status uses the last 24 hours. "Open settings" only opens the page\'s settings; it changes nothing.', $text);
            $this->assertStringContainsString('Fix B Fix now 24 h: 6 of 12 failed (50.0%) · 6 sent 3 days: 6 of 12 failed (50.0%) · 6 sent'
                . ' Other send error. Open History for this page to see the error. Last failed: 2026-11-30 10:00 · Last sent: 2026-11-30 09:00 Open settings', $text);
            $this->assertStringContainsString('Last failed: 2026-11-28 10:00 · Last sent: none in 3 days', $text);
            $this->assertStringContainsString('Back again Recovered 24 h: 0 of 5 failed (0%) · 5 sent 3 days: 5 of 10 failed (50.0%) · 5 sent'
                . ' Other send error. The page is sending again. Last failed: 2026-11-28 10:00 · Last sent: 2026-11-30 11:00 Open settings', $text);
            $this->assertStringContainsString('Not ready · Needs a test send · 1,234 unsent, latest 2026-11-30 06:00 Open settings', $text);
            $this->assertSame(10, substr_count($html, '>Open settings</a>'), 'one link for each page');
            $this->assertStringContainsString('href="' . e(route('page-settings.index', ['q' => 'Fix B'])) . '"', $html);
            $this->assertSame(0, preg_match('~>\s*Fix\s*</a>~', $html), 'the old link text');
            $this->assertStringNotContainsString('goes away', $html);
            $this->assertStringNotContainsString('Needs setup (', $html);
        }
    }

    public function test_S_330_4_3_with_nothing_to_show_there_is_no_box_and_the_cannot_be_reached_line_is_unchanged(): void
    {
        $this->actingAs($this->user());
        $this->rows('Page Fine', 'sent', 20, now()->subHours(2));
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $this->assertNull($this->section($url));
            $this->get($url)->assertDontSee('unreachable-info', false);
        }

        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G'] as $i => $name) $this->failed("Gone $name", 8 - $i, now()->subHours(2), self::E551);
        $this->travel(61)->seconds();
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $this->assertNull($this->section($url), 'unreachable customers alone show no box');
            $this->assertSame(1, preg_match('~<p id="unreachable-info" class="mb-3 text-xs text-gray-500">(.*?)</p>~s', $this->get($url)->getContent(), $m));
            $this->assertSame('Hindi na maabot ang customer (na-block / deactivated), 35 sa huling 3 araw: Gone A 8, Gone B 7, Gone C 6, Gone D 5, Gone E 4 +2 pa Gone F 3, Gone G 2', $this->text($m[1]));
        }
        $this->get('/chatblast/history')->assertOk()->assertDontSee('unreachable-info', false)->assertDontSee('id="needs-setup"', false);
    }

    public function test_S_330_4_4_the_box_works_with_the_keyboard_fits_a_phone_and_says_the_status_in_words(): void
    {
        $this->actingAs($this->user());
        $long = str_repeat('Verylongpagename', 8);
        $this->failed($long, 6, now()->subHours(2));
        $this->failed('Page Back', 5, now()->subHours(50));
        $this->rows('Page Back', 'sent', 5, now()->subHours(1));
        $this->rows('Page Setup', 'no_config', 3, now()->subHours(1), ['reason' => str_repeat('Verylongreason', 10)]);

        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $html = $this->section($url);
            $this->assertNotNull($html, $url);
            // Keyboard: button na may aria state, at mga details na may summary (walang div na may click).
            $this->assertStringContainsString('<button id="needs-setup-toggle" type="button" aria-expanded="false" aria-controls="needs-setup-body"', $html);
            $this->assertSame(2, substr_count($html, '<details'));
            $this->assertSame(2, substr_count($html, '<summary'));
            $this->assertSame(0, preg_match('~onclick|tabindex~', $html));
            $this->assertGreaterThanOrEqual(6, substr_count($html, 'focus-visible:ring-2'), 'the button, both lists and the three links show the focus');
            // Ang script ang nagpapalit ng aria-expanded kasama ng hidden.
            $this->get($url)->assertSee("btn.setAttribute('aria-expanded', open ? 'true' : 'false')", false);
            // Phone: napuputol ang mahabang pangalan at dahilan, at walang nakapirming lapad o table.
            $this->assertSame(1, preg_match('~<span class="([^"]*)">' . $long . '</span>~', $html, $m));
            $this->assertStringContainsString('[overflow-wrap:anywhere]', $m[1]);
            $this->assertSame(1, preg_match('~<span class="([^"]*)">· (Verylongreason)+</span>~', $html, $m));
            $this->assertStringContainsString('[overflow-wrap:anywhere]', $m[1]);
            $this->assertSame(0, preg_match('~<table|min-w-\[|\bw-\d{2,}|overflow-x~', $html));
            // Ang status ay salita, hindi kulay lang.
            $this->assertSame(1, preg_match('~<span[^>]*data-status="Fix now"[^>]*>Fix now</span>~', $html));
            $this->assertSame(1, preg_match('~<span[^>]*data-status="Recovered"[^>]*>Recovered</span>~', $html));
        }
    }

    // S-330.5 Database load

    /** Ang dami ng query ng isang pagbuo ng 30efeeca (Schema::hasTable at apat sa botcake_messages). */
    private const QUERIES_BEFORE = 5;

    public function test_S_330_5_1_one_build_runs_the_same_number_of_queries_for_1_and_for_30_pages(): void
    {
        $seed = function (int $from, int $to) {
            for ($i = $from; $i <= $to; $i++) {
                $this->failed("Page $i", 6, now()->subHours(2));
                $this->failed("Page $i", 1, now()->subHours(2), self::E551);
                $this->rows("Page $i", 'sent', 2, now()->subHours(3));
                $this->rows("Page $i", 'field_mismatch', 1, now()->subHours(3));
                $this->rows("Page $i", 'no_config', 1, now()->subHours(3), ['reason' => 'missing token']);
            }
        };
        $seed(1, 1);
        $one = count($this->queries(fn () => $this->assertCount(1, $this->box()['pages'])));
        $seed(2, 30);
        Cache::flush();
        $thirty = count($this->queries(fn () => $this->assertCount(30, $this->box()['pages'])));

        $this->assertSame([self::QUERIES_BEFORE, self::QUERIES_BEFORE], [$one, $thirty], 'the same as before the change: 0 added');
        // Ang list(), unreachable() at screen() ay iisang pagbuo.
        $this->assertCount(0, $this->queries(function () {
            $this->service()->list();
            $this->service()->unreachable();
            $this->service()->screen();
        }));
    }

    public function test_S_330_5_1_the_failed_rows_are_read_in_chunks_and_each_one_is_counted_once(): void
    {
        $this->assertSame(1000, ChatblastNeedsSetup::CHUNK);
        // Iisang segundo ang hangganan ng chunk: walang row na nauulit o nalalaktawan.
        $this->failed('Page Alpha', 400, now()->subHour(), '{"message":"(#2022) a"}');
        $this->failed('Page Alpha', 900, now()->subHours(2));
        $this->failed('Page Alpha', 400, now()->subHours(30));
        $this->failed('Page Alpha', 300, now()->subHours(2), self::E551);
        $this->rows('Page Alpha', 'sent', 10, now()->subHours(4));

        $queries = $this->queries(fn () => $this->assertSame([
            "24 h: 1,300 of 1,610 failed (80.7%) · 10 sent · 300 can't be reached", "3 days: 1,700 of 2,010 failed (84.6%) · 10 sent · 300 can't be reached",
        ], $this->pages()['Page Alpha']['lines']));

        $steps = array_values(array_filter($queries, fn ($q) => str_contains($q->sql, '"steps"') && in_array('failed', $q->bindings, true)));
        $this->assertCount(3, $steps, '2,000 rows: two full chunks, then an empty one');
        foreach ($steps as $q) $this->assertStringEndsWith('order by "created_at" asc, "id" asc limit 1000', $q->sql);
        $this->assertSame([['page' => 'Page Alpha', 'count' => 300]], $this->service()->unreachable());
        $this->assertSame([['Page Alpha', 'Send failed', 1700]], array_map(fn ($r) => [$r['page'], $r['group'], $r['count']], $this->service()->list()));
        $this->assertSame('Other send error', $this->pages()['Page Alpha']['error']);
    }

    public function test_S_330_5_2_every_query_is_limited_by_the_plain_created_at_and_steps_are_read_for_failed_rows_only(): void
    {
        $this->failed('Page Alpha', 1500, now()->subHours(2));
        $this->rows('Page Alpha', 'field_mismatch', 5, now()->subHours(2));
        $this->rows('Page Alpha', 'sent', 5, now()->subHours(2));

        $queries = array_values(array_filter($this->queries(fn () => $this->box()), fn ($q) => str_contains($q->sql, 'from "botcake_messages"')));
        $this->assertCount(5, $queries, 'the grouped list query, two chunks of failed, one of field_mismatch, the grouped sent and unknown');
        $since = now()->subDays(3)->toDateTimeString();
        foreach ($queries as $q) {
            [$select, $rest] = explode(' where ', $q->sql, 2);
            $where = preg_split('/ (group|order) by /', $rest)[0];
            $this->assertStringContainsString('"created_at" >= ?', $where, $q->sql);
            $this->assertSame(0, preg_match('/\b(?!in\b|and\b|or\b|not\b)\w+\s*\(/i', $where), 'no function in WHERE: ' . $where);
            $dates = array_map('strval', array_filter($q->bindings, fn ($b) => preg_match('/^\d{4}-\d\d-\d\d /', (string) $b)));
            $this->assertGreaterThanOrEqual($since, min($dates), 'never older than 3 days');
            if (preg_match('/ group by (.*)$/', $q->sql, $m)) $this->assertStringStartsWith('page_name, status', str_replace('"', '', $m[1]));
            if (str_contains($select, 'steps')) {
                $this->assertStringStartsWith('"status" = ?', $where);
                $this->assertContains($q->bindings[0], ['failed', 'field_mismatch']);
            }
        }
        $this->assertCount(1, array_filter($queries, fn ($q) => str_contains($q->sql, 'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END)')),
            'one grouped query for the three time ranges');
    }

    public function test_S_330_5_3_a_second_view_within_the_cache_time_runs_none_of_these_queries(): void
    {
        $this->assertGreaterThanOrEqual(60, ChatblastNeedsSetup::TTL);
        $this->assertLessThanOrEqual(120, ChatblastNeedsSetup::TTL);
        $this->actingAs($this->user());
        $this->failed('Page Alpha', 6, now()->subHours(2));
        $ours = fn (array $queries) => count(array_filter($queries, fn ($q) => str_contains($q->sql, 'from "botcake_messages"')
            && preg_match('/"steps"|SUM\(CASE|MAX\(created_at\)/', $q->sql)));

        $this->assertSame(4, $ours($this->queries(fn () => $this->section('/chatblast/page-settings'))));
        $this->travel(ChatblastNeedsSetup::TTL - 1)->seconds();
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            $this->assertSame(0, $ours($this->queries(fn () => $this->assertNotNull($this->section($url)))), $url);
        }
        $this->travel(2)->seconds();
        $this->assertSame(4, $ours($this->queries(fn () => $this->section('/chatblast'))), 'built again after the cache time');
    }

    public function test_S_330_5_3_while_another_request_builds_the_last_result_is_used_for_up_to_10_minutes(): void
    {
        $this->failed('Page Alpha', 6, now()->subHours(2));
        $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses());
        $this->failed('Page Beta', 6, now()->subHours(2));

        $this->travel(599)->seconds();
        $lock = Cache::lock(ChatblastNeedsSetup::LOCK, 3600);
        $this->assertTrue($lock->get());
        $this->assertCount(0, $this->queries(fn () => $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses())));
        $this->assertSame(['Page Alpha'], array_column($this->service()->list(), 'page'));
        Sleep::assertNeverSlept();

        $this->travel(2)->seconds();
        $this->assertCount(0, $this->queries(fn () => $this->assertNull($this->box())), 'too old to show');

        $lock->release();
        $this->assertEqualsCanonicalizing(['Page Alpha', 'Page Beta'], array_keys($this->statuses()));
    }

    public function test_S_330_5_3_without_a_last_result_a_request_waits_a_short_fixed_time_and_shows_the_page_without_the_box(): void
    {
        $this->actingAs($this->user());
        $this->failed('Page Alpha', 6, now()->subHours(2));
        $this->failed('Page Alpha', 1, now()->subHours(2), self::E551);
        $lock = Cache::lock(ChatblastNeedsSetup::LOCK, 3600);
        $this->assertTrue($lock->get());

        $this->assertSame(['box' => null, 'unreachable' => []], $this->service()->screen());
        Sleep::assertSequence(array_map(fn () => Sleep::for(200)->milliseconds(), range(1, 10)));
        foreach (['/chatblast', '/chatblast/page-settings'] as $url) {
            Sleep::fake();
            $this->assertNull($this->section($url), 'the page without the box');
            Sleep::assertSleptTimes(10);
        }
        // Ang JSON ay hindi nagsasabing "walang problema" kapag wala pang bilang.
        $this->getJson('/chatblast/needs-setup.json')->assertStatus(503);

        // Natapos ng may hawak ang pagbuo habang naghihintay: ang resulta nito ang gamit, walang query.
        $lock->release();
        $this->box();
        $built = Cache::get(ChatblastNeedsSetup::CACHE);
        Cache::forget(ChatblastNeedsSetup::CACHE);
        $this->assertTrue($lock->get());
        Sleep::fake();
        $slept = 0;
        Sleep::whenFakingSleep(function () use (&$slept, $built) {
            if (++$slept === 3) Cache::put(ChatblastNeedsSetup::CACHE, $built, 600);
        });
        $this->assertCount(0, $this->queries(fn () => $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses())));
        $this->assertSame(3, $slept);
    }

    public function test_S_330_5_3_a_failed_build_never_breaks_the_page_and_is_not_tried_again_at_once(): void
    {
        $this->actingAs($this->user());
        $this->failed('Page Alpha', 6, now()->subHours(2));
        // Ang sent_at ay nasa query nang walang quotes, kaya error talaga (ang nawawalang "steps" ay ginagawang text ng sqlite).
        $broken = function (callable $run) {
            Schema::table('botcake_messages', fn ($t) => $t->renameColumn('sent_at', 'sent_at_gone'));
            $run();
            Schema::table('botcake_messages', fn ($t) => $t->renameColumn('sent_at_gone', 'sent_at'));
        };

        // Walang nakaraang resulta: ang page na walang box.
        $broken(function () {
            $this->assertNull($this->section('/chatblast'));
            $this->assertCount(0, $this->queries(fn () => $this->assertNull($this->box())), 'not tried again at once');
            $this->assertNull($this->section('/chatblast/page-settings'));
            $this->getJson('/chatblast/needs-setup.json')->assertStatus(503);
        });
        Sleep::assertNeverSlept();
        $this->travel(61)->seconds();
        $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses(), 'the lock was released and the next build works');

        // May nakaraang resulta: iyon ang ipinapakita.
        $this->travel(61)->seconds();
        $broken(function () {
            $this->assertStringContainsString('Page Alpha', (string) $this->section('/chatblast'));
            $this->assertCount(0, $this->queries(fn () => $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses())));
        });
        $this->travel(541)->seconds();
        $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses());
    }

    public function test_S_330_5_4_cached_data_of_the_old_shape_is_never_read_as_the_new_shape(): void
    {
        $old = ['list' => [['page' => 'Old Page', 'group' => 'Send failed', 'count' => 62, 'latest' => '2026-11-30 11:59']], 'unreachable' => [['page' => 'Old Page', 'count' => 1]]];
        $this->assertNotSame('chatblast:needs-setup', ChatblastNeedsSetup::CACHE, 'a new key, so a revert does not read the new shape either');
        $this->failed('Page Alpha', 6, now()->subHours(2));
        $this->actingAs($this->user());
        $now = now()->getTimestamp();

        foreach (['chatblast:needs-setup', ChatblastNeedsSetup::CACHE] as $key) {
            foreach ([$old, 'text', ['v' => 1, 'at' => $now, 'data' => $old], ['v' => ChatblastNeedsSetup::VERSION, 'at' => $now, 'data' => $old]] as $cached) {
                Cache::flush();
                Cache::put($key, $cached, 600);
                $this->assertSame(['Page Alpha' => 'Fix now'], $this->statuses());
                $this->assertSame(['Page Alpha'], array_column($this->service()->list(), 'page'));
                $this->assertStringNotContainsString('Old Page', (string) $this->section('/chatblast'));
            }
        }
        Cache::flush();
        $this->box();
        $this->assertNull(Cache::get('chatblast:needs-setup'), 'the old key is never written');
    }
}
