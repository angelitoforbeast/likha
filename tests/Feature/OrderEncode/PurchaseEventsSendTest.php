<?php

namespace Tests\Feature\OrderEncode;

use App\Models\MacroOutput;
use App\Services\Chatbot\GatewayProvider;
use App\Services\OrderEncode\PurchaseEvents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 327: ang tawag sa gateway, isang beses kada order (S-327.3), ang halaga at oras (S-327.4), ang mga sagot (S-327.5.1, 5.2). */
class PurchaseEventsSendTest extends PurchaseEventsTestCase
{
    /** Pinapatakbo ulit ang order sa oras ng next_at nito (sweep, saka ang job). */
    private function again(MacroOutput $row): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::createFromTimestamp((int) $this->event($row)->next_at, 'Asia/Manila'));
        $this->sweep();
    }

    // ---- S-327.3: isang event kada order ----

    public function test_s_327_3_1_the_call_matches_the_gateway_contract_exactly(): void
    {
        $row = $this->newOrder(['botcake_psid' => '7001', 'COD' => '₱1,299.5']);
        $this->at(30);
        $this->work();

        $r = $this->seen[0];
        $this->assertSame(['POST', self::POST_URL], [$r->method(), $r->url()]);
        $this->assertSame(['Bearer ' . self::KEY, 'application/json', 'application/json'], [$r->header('Authorization')[0], $r->header('Accept')[0], $r->header('Content-Type')[0]]);
        $this->assertSame(['psid' => '7001', 'value' => '1299.50', 'currency' => 'PHP', 'event_time' => $row->created_at->getTimestamp(), 'order_ref' => 'likha-order-' . $row->id], $r->data());
        $this->assertSame(['sent', null, 1], $this->outcome($row));
        $this->assertSame([200, null], [(int) $this->event($row)->http_status, $this->event($row)->next_at]);
        $this->assertNotNull($this->event($row)->sent_at);

        // Ang mga patakaran ng gateway (071: PurchaseEventController).
        $this->assertMatchesRegularExpression('/\A\d{1,32}\z/', $r['psid']);
        $this->assertTrue(is_numeric($r['value']) && $r['value'] > 0);
        $this->assertMatchesRegularExpression('/\A[\x21-\x7E]{1,100}\z/', $r['order_ref']);
        $this->assertIsInt($r['event_time']);
    }

    public function test_s_327_3_1_the_call_has_a_5_s_connect_and_60_s_total_limit_and_follows_no_redirect(): void
    {
        $this->newOrder();
        $this->work();

        $this->assertSame([5, 60, false], [$this->options['connect_timeout'], $this->options['timeout'], $this->options['allow_redirects']]);
    }

    public function test_s_327_3_1_the_address_and_key_are_the_ones_message_sends_use(): void
    {
        config(['services.gateway.urls' => 'incepxion=https://second.example.test/api', 'services.gateway.key' => 'fbs_global']);
        $this->setting('chatbot', 'gateway_app', 'incepxion');
        $q = (new GatewayProvider())->request(self::PAGE, self::PAGE_ID, '7001', [], 'ref');
        $this->newOrder();
        $this->work();

        $this->assertSame('https://second.example.test/api/v1/pages/1001/messages', $q['url']);
        $this->assertSame(str_replace('/messages', '/purchase-events', $q['url']), $this->seen[0]->url());
        $this->assertSame(['Bearer ' . $q['key'], 'incepxion'], [$this->seen[0]->header('Authorization')[0], $q['route']]);
    }

    public function test_s_327_3_1_the_page_is_sent_whichever_bot_replies_and_needs_its_own_gateway_key(): void
    {
        $this->setting('chatbot', 'provider', 'botcake');
        $this->newOrder();
        $this->work();
        $this->assertCount(1, $this->seen);

        // Ang susi ng buong gateway ay hindi sa page: walang gateway ang page na ito.
        config(['services.gateway.key' => 'fbs_global']);
        $this->secondPage();
        $this->clear('forbeast', 'token', 'Page Dos');
        $row = $this->newOrder(['PAGE' => 'Page Dos'], '2002');
        $this->work();
        config(['services.gateway.url' => '']);
        $none = $this->newOrder();
        $this->work();

        $this->assertSame('skipped:no_gateway', $this->event($row)->state);
        $this->assertSame('skipped:no_gateway', $this->event($none)->state);
        $this->assertCount(1, $this->seen);
    }

    public function test_s_327_3_2_two_dispatches_and_a_job_that_runs_again_after_200_make_one_call(): void
    {
        $row = $this->newOrder();
        PurchaseEvents::created($row, self::PAGE_ID);
        $this->assertSame(1, $this->pushed());
        $this->work();
        $this->send($row);
        $this->send($row);

        $this->assertCount(1, $this->seen);
        $this->assertSame(['sent', null, 1], $this->outcome($row));
    }

    public function test_s_327_3_2_two_workers_at_once_make_one_call(): void
    {
        $row = $this->newOrder();
        $this->answers = [function () use ($row) {
            $this->send($row); // ang ikalawang worker habang nasa tawag ang una

            return [200, self::SENT];
        }];
        $this->send($row);

        $this->assertCount(1, $this->seen);
        $this->assertSame(['sent', null, 1], $this->outcome($row));
    }

    public function test_s_327_3_2_a_job_killed_between_the_call_and_its_write_calls_again_with_the_same_data(): void
    {
        $row = $this->newOrder();
        $this->answers = [function () use ($row) {
            $this->killed = DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->first(); // ang estado sa gitna ng tawag

            return [200, self::SENT];
        }, [200, self::SENT]];
        $this->send($row);
        DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->update((array) $this->killed); // hindi naisulat ang resulta
        $this->assertSame('sending', $this->event($row)->state);

        MacroOutput::whereKey($row->id)->update(['COD' => '1']);
        $this->at(599);
        $this->sweep();
        $this->assertCount(1, $this->seen, 'not before the safe time');
        $this->at(600);
        $this->sweep();

        $this->assertCount(2, $this->seen);
        $this->assertSame([$this->seen[0]->url(), $this->seen[0]->data()], [$this->seen[1]->url(), $this->seen[1]->data()]);
        $this->assertSame(['sent', null, 2], $this->outcome($row));
    }

    private ?object $killed = null;

    public function test_s_327_3_2_a_late_worker_does_not_overwrite_the_newer_call(): void
    {
        $row = $this->newOrder();
        $this->answers = [function () use ($row) {
            $this->at(600); // ang unang worker ay natigil nang lampas sa ligtas na oras, at inulit ng sweep ang order
            app(PurchaseEvents::class)->sweep();
            $this->answers = [0];
            $this->send($row);

            return [422, ['message' => 'late']];
        }];
        $this->send($row);

        $this->assertSame(['waiting', 'no_answer', 2], $this->outcome($row));
    }

    public function test_s_327_3_2_a_late_worker_does_not_end_a_newer_call_that_is_still_running(): void
    {
        $row = $this->newOrder();
        $this->answers = [function () use ($row) {
            // Ang ikalawang subok ay nasa tawag pa nito (parehong estado, ibang bilang) nang sumagot ang una.
            DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->where('state', 'sending')->update(['attempts' => 2]);

            return [422, ['message' => 'late']];
        }];
        $this->send($row);

        $this->assertSame(['sending', null, 2], $this->outcome($row));
    }

    public function test_s_327_3_3_a_changed_cod_or_key_keeps_the_same_event(): void
    {
        $this->answers = [0, [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        MacroOutput::whereKey($row->id)->update(['COD' => '1', 'created_at' => '2026-10-20 00:00:00']);
        $this->setting('forbeast', 'token', 'fbp_new_key', true);
        $this->again($row);

        $this->assertSame($this->seen[0]->data(), $this->seen[1]->data());
        $this->assertSame('Bearer fbp_new_key', $this->seen[1]->header('Authorization')[0]);
        $this->assertSame('sent', $this->event($row)->state);
    }

    /** @return array<string, array{0: \Closure}> */
    public static function moves(): array
    {
        return [
            'the page id' => [fn (self $t) => $t->setting('botcake', 'page_id', '9009')],
            'the address' => [fn () => config(['services.gateway.url' => 'https://other.example.test/api'])],
            'the route (another Meta app)' => [function (self $t) {
                config(['services.gateway.urls' => 'incepxion=https://second.example.test/api']);
                $t->setting('chatbot', 'gateway_app', 'incepxion');
            }],
            'the gateway' => [function (self $t) {
                config(['services.incepxionbot.url' => 'https://incx.example.test/api']);
                $t->setting('incepxionbot', 'token', 'fbp_other', true);
                $t->setting('chatbot', 'gateway', 'incepxionbot');
            }],
            'the site (another order_ref)' => [fn () => config(['order_encode.forbeast.site' => 'incepxion'])],
        ];
    }

    #[DataProvider('moves')]
    public function test_s_327_3_3_a_move_after_the_first_call_never_calls_again(\Closure $move): void
    {
        $this->answers = [0];
        $row = $this->newOrder();
        $this->work();
        $move($this);
        $this->again($row);

        $this->assertCount(1, $this->seen);
        $this->assertSame(['failed', 'target_changed', 1], $this->outcome($row));
    }

    public function test_s_327_3_3_before_the_first_call_a_new_address_is_used_but_a_new_page_id_is_not(): void
    {
        $row = $this->newOrder();
        config(['services.gateway.url' => 'https://other.example.test/api']);
        $this->work();
        $this->assertSame('https://other.example.test/api/v1/pages/1001/purchase-events', $this->seen[0]->url());

        $b = $this->newOrder();
        $this->setting('botcake', 'page_id', '9009'); // ang PSID ay sa lumang page
        $this->work();
        $this->assertSame(['failed', 'target_changed', 0], $this->outcome($b));
        $this->assertCount(1, $this->seen);
        $this->assertSame('sent', $this->event($row)->state);
    }

    public function test_s_327_3_4_the_two_sites_never_share_a_reference_and_no_site_key_sends_nothing(): void
    {
        $this->assertSame('likha-order-55', PurchaseEvents::ref(55));
        config(['app.url' => 'https://incepxion.example.test']);
        $this->assertSame('incepxion-order-55', PurchaseEvents::ref(55));
        config(['order_encode.forbeast.site' => 'Likha']);
        $this->assertSame('likha-order-55', PurchaseEvents::ref(55));

        foreach ([['', 'https://app.example.test'], ['', ''], ['', 'https://likha-incepxion.example.test'], ['shop', 'https://likha.example.test'], ['lik ha', 'https://likha.example.test']] as [$site, $url]) {
            config(['order_encode.forbeast.site' => $site, 'app.url' => $url]);
            $this->assertNull(PurchaseEvents::ref(55), "'$site' at '$url'");
            $this->assertNull($this->event($this->newOrder()));
        }

        config(['order_encode.forbeast.site' => '', 'app.url' => 'https://likha.example.test']);
        $row = $this->newOrder();
        config(['app.url' => '']);
        $this->work();
        $this->assertSame(['failed', 'no_site', 0], $this->outcome($row));
        $this->assertSame([], $this->seen);
    }

    // ---- S-327.4: ang halaga at oras ----

    /** @return array<int, array{0: string, 1: ?string}> */
    public static function cods(): array
    {
        return [
            ['499', '499.00'], ['499.00', '499.00'], ['499.5', '499.50'], ['1,299.50', '1299.50'], ['₱1,299', '1299.00'], ['₱ 1,299', '1299.00'],
            ['PHP 499', '499.00'], ['php499', '499.00'], [' 499 ', '499.00'], ["\u{00A0}499\u{00A0}", '499.00'], ['0.01', '0.01'], ['12,345,678.90', '12345678.90'],
            ['999999999.99', '999999999.99'], ['999,999,999.99', '999999999.99'],
            ['0', null], ['0.00', null], ['-499', null], ['+499', null], ['', null], ['   ', null], ['free', null], ['499 pesos', null], ['499-599', null],
            ['499 / 599', null], ['499 599', null], ['1,29', null], ['12,34', null], ['1,2999', null], ['1299,500', null], [',499', null], ['499.', null],
            ['.50', null], ['499.123', null], ['1000000000', null], ['1,000,000,000', null], ['４９９', null], ['٤٩٩', null], ['0499', null], ['1e3', null],
            ['0x1F', null], ['₱₱499', null], ['$499', null], ["499\n599", null], ["\xFF499", null], ['PHP', null], ['1.299,00', null],
        ];
    }

    #[DataProvider('cods')]
    public function test_s_327_4_1_the_cod_is_the_exact_decimal_or_not_ready(string $cod, ?string $value): void
    {
        $this->assertSame($value, PurchaseEvents::amount($cod));
    }

    /** @return array<string, array{0: int}> */
    public static function checks(): array
    {
        return ['1 minute' => [60], '5 minutes' => [300], '15 minutes' => [900], '60 minutes' => [3600]];
    }

    #[DataProvider('checks')]
    public function test_s_327_4_2_a_cod_filled_later_is_sent_at_the_next_check(int $ready): void
    {
        $row = $this->newOrder(['COD' => null]);
        $this->assertSame(['waiting', 'no_value', 0, 0], [...$this->outcome($row), $this->pushed()]);
        foreach ([60, 300, 900, 3600] as $at) {
            $this->assertSame($at, $this->next($row));
            if ($at === $ready) MacroOutput::whereKey($row->id)->update(['COD' => '₱1,299']);
            $this->at($at - 1);
            $this->sweep();
            $this->assertCount(0, $this->seen);
            $this->at($at);
            $this->sweep();
            if ($at === $ready) break;
        }

        $this->assertSame(['sent', '1299.00'], [$this->event($row)->state, $this->seen[0]['value']]);
        $this->assertSame($row->created_at->getTimestamp(), $this->seen[0]['event_time'], 'the time is still when the order was made');
    }

    public function test_s_327_4_2_a_cod_that_is_never_ready_is_skipped_after_the_60_minute_check(): void
    {
        $row = $this->newOrder(['COD' => 'ask']);
        foreach ([60, 300, 900, 3600] as $at) {
            $this->at($at);
            $this->sweep();
        }
        MacroOutput::whereKey($row->id)->update(['COD' => '499']);
        $this->at(7200);
        $this->sweep();

        $this->assertSame(['skipped:no_value', 'no_value', 0], $this->outcome($row));
        $this->assertSame([], $this->seen);
    }

    public function test_s_327_4_2_the_value_is_saved_before_the_first_call(): void
    {
        $row = $this->newOrder(['COD' => null]);
        MacroOutput::whereKey($row->id)->update(['COD' => '499']);
        $saved = null;
        $this->answers = [function () use ($row, &$saved) {
            $saved = [$this->event($row)->state, $this->event($row)->value, (int) $this->event($row)->attempts];

            return [200, self::SENT];
        }];
        $this->at(60);
        $this->sweep();

        $this->assertSame(['sending', '499.00', 1], $saved);
    }

    public function test_s_327_4_3_the_event_time_is_when_the_row_was_made_whatever_the_database_session_says(): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-10-24 00:00:00', 'Asia/Manila')); // hatinggabi ng Manila
        $row = $this->newOrder(['TIMESTAMP' => '09:00 01-01-2020', 'ts_date' => '2020-01-01']);
        // Ang session ng database sa ibang oras (hal. UTC) ay ibang created_at ang ibinabalik: hindi ito binabasa.
        MacroOutput::whereKey($row->id)->update(['created_at' => '2026-10-23 16:00:00']);
        $this->work();

        $this->assertSame(strtotime('2026-10-23T16:00:00Z'), $this->seen[0]['event_time']);
    }

    public function test_s_327_4_3_an_event_of_just_6_days_is_sent_and_an_older_one_never_is(): void
    {
        $a = $this->newOrder();
        $this->at(6 * 86400);
        $this->work();
        $this->assertSame('sent', $this->event($a)->state);

        $b = $this->newOrder();
        $this->at(12 * 86400 + 1);
        $this->work();
        $this->assertSame(['failed', 'too_old', 0], $this->outcome($b));
        $this->assertCount(1, $this->seen);
    }

    public function test_s_327_4_3_a_clock_a_little_ahead_changes_nothing_in_the_event(): void
    {
        $row = $this->newOrder();
        $this->at(-120); // ang worker ay nasa server na huli nang 2 minuto ang orasan
        $this->work();

        $this->assertSame($row->created_at->getTimestamp(), $this->seen[0]['event_time']);
    }

    // ---- S-327.5.1, 5.2: ang mga sagot at ang ulit ----

    /** @return array<string, array{0: mixed, 1: string, 2: ?string, 3?: ?int, 4?: ?int}> sagot, estado, error_code, meta_code, meta_subcode */
    public static function replies(): array
    {
        $err = fn (int $http, mixed $code) => [$http, ['error' => ['code' => $code, 'message' => 'SENTINEL']]];

        return [
            '200 sent' => [[200, self::SENT], 'sent', null],
            '200 without status' => [[200, ['ok' => true]], 'waiting', 'not_confirmed'],
            '200 failed' => [[200, ['status' => 'failed']], 'waiting', 'not_confirmed'],
            '200 status of another type' => [[200, ['status' => ['sent']]], 'waiting', 'not_confirmed'],
            '200 invalid JSON' => [[200, '{"status":"sent"'], 'waiting', 'not_confirmed'],
            '200 html' => [[200, '<html>sent</html>'], 'waiting', 'not_confirmed'],
            '200 a body that is too long' => [[200, '{"status":"sent","x":"' . str_repeat('a', 70000) . '"}'], 'waiting', 'not_confirmed'],
            '202 sent' => [[202, self::SENT], 'waiting', 'not_confirmed'],
            'redirect' => [[302, '', ['Location' => 'https://evil.example.test/']], 'failed', 'redirect'],
            'no answer' => [0, 'waiting', 'no_answer'],
            '401' => [$err(401, 'unauthorized'), 'held', 'unauthorized'],
            '403 page_kept' => [$err(403, 'page_kept'), 'held', 'page_kept'],
            '404 page_not_found' => [$err(404, 'page_not_found'), 'held', 'page_not_found'],
            '404 unknown_host' => [$err(404, 'unknown_host'), 'held', 'unknown_host'],
            '404 html (no endpoint yet)' => [[404, '<html>'], 'held', 'http_404'],
            '409 app_not_connected' => [$err(409, 'app_not_connected'), 'held', 'app_not_connected'],
            '409 in_progress' => [$err(409, 'in_progress'), 'waiting', 'in_progress'],
            '409 unknown' => [$err(409, 'other'), 'failed', 'http_409'],
            '422 validation' => [[422, ['message' => 'SENTINEL', 'errors' => ['psid' => ['SENTINEL']]]], 'failed', 'http_422'],
            '422 page_not_connected' => [$err(422, 'page_not_connected'), 'failed', 'page_not_connected'],
            '422 page_not_sendable' => [$err(422, 'page_not_sendable'), 'failed', 'page_not_sendable'],
            '418 unknown' => [$err(418, 'fbp_test_page_key'), 'failed', 'http_418'],
            '408 unknown 4xx' => [[408, ''], 'failed', 'http_408'],
            'error code of another type' => [$err(401, ['unauthorized']), 'held', 'http_401'],
            'a very long error code' => [$err(401, str_repeat('unauthorized', 50)), 'held', 'http_401'],
            'error as text' => [[401, ['error' => 'unauthorized']], 'held', 'http_401'],
            '429' => [[429, ''], 'waiting', 'http_429'],
            '500' => [[500, ''], 'waiting', 'http_500'],
            '503' => [[503, '<html>'], 'waiting', 'http_503'],
            '502 html' => [[502, '<html>'], 'waiting', 'http_502'],
            '502 no Meta code' => [self::meta(null), 'waiting', 'http_502'],
            '502 rate limit' => [self::meta(4), 'waiting', 'http_502', 4],
            '502 invalid parameter' => [self::meta(100, 33), 'waiting', 'http_502', 100, 33],
            '502 Meta 9' => [self::meta(9), 'waiting', 'http_502', 9],
            '502 Meta 300' => [self::meta(300), 'waiting', 'http_502', 300],
            '502 capability' => [self::meta(3), 'failed:setup', 'meta_permission', 3],
            '502 permission 10' => [self::meta(10, 2018), 'failed:setup', 'meta_permission', 10, 2018],
            '502 permission 200' => [self::meta(200), 'failed:setup', 'meta_permission', 200],
            '502 permission 299' => [self::meta(299), 'failed:setup', 'meta_permission', 299],
            '502 session' => [self::meta(102), 'failed:setup', 'meta_token', 102],
            '502 token' => [self::meta(190, 460), 'failed:setup', 'meta_token', 190, 460],
            '503 with a Meta code' => [[503, self::meta(190)[1]], 'waiting', 'http_503', 190],
            '502 code as text' => [[502, ['status' => 'failed', 'meta_code' => '190']], 'waiting', 'http_502'],
            '502 code too big' => [[502, ['status' => 'failed', 'meta_code' => 99999999999, 'meta_subcode' => -1]], 'waiting', 'http_502'],
        ];
    }

    #[DataProvider('replies')]
    public function test_s_327_5_1_each_answer_gives_the_right_state(mixed $answer, string $state, ?string $code, ?int $meta = null, ?int $sub = null): void
    {
        $this->answers = [$answer];
        $row = $this->newOrder();
        $this->work();

        // held (amendment 1): tinanggihan bago ang Meta; waiting, walang nagamit na subok, 30 minuto bago ang susunod.
        $held = $state === 'held';
        if ($held) $state = 'waiting';
        $e = $this->event($row);
        $this->assertSame([$state, $code, $held ? 0 : 1], $this->outcome($row));
        $this->assertSame([$meta, $sub], [$e->meta_code === null ? null : (int) $e->meta_code, $e->meta_subcode === null ? null : (int) $e->meta_subcode]);
        $this->assertSame($answer === 0 ? null : $answer[0], $e->http_status === null ? null : (int) $e->http_status);
        $this->assertSame($state === 'waiting' ? ($held ? 1800 : 60) : null, $e->next_at === null ? null : $this->next($row));
        $this->assertSame($held || str_starts_with($state, 'failed') ? now()->getTimestamp() : null, $e->failed_at === null ? null : (int) $e->failed_at);
        $this->assertCount(1, $this->seen, 'one call, no automatic retry, no second address');
    }

    public function test_s_327_5_1_any_other_client_exception_is_no_answer(): void
    {
        $this->answers = [fn () => throw new \RuntimeException('SENTINEL Bearer fbp_test_page_key')];
        $row = $this->newOrder();
        $this->work();

        $this->assertSame(['waiting', 'no_answer', 1], $this->outcome($row));
    }

    public function test_s_327_5_2_the_retry_times_and_the_last_try(): void
    {
        $this->answers = [0];
        $row = $this->newOrder();
        $this->work();
        $at = 0;
        foreach ([60, 300, 1800, 7200, 21600, 43200] as $i => $gap) {
            $this->assertSame(['waiting', 'no_answer', $i + 1], $this->outcome($row));
            $this->assertSame($at + $gap, $this->next($row));
            $at += $gap;
            $this->at($at - 1);
            $this->sweep();
            $this->assertCount($i + 1, $this->seen, 'not early');
            $this->at($at);
            $this->sweep();
        }

        $this->assertSame(['failed', 'no_answer', 7], $this->outcome($row));
        $this->assertCount(7, $this->seen);
        $this->assertCount(1, array_unique(array_map(fn (Request $r) => $r->url() . $r->body(), $this->seen)), 'the same data each time');
        $this->at($at + 86400);
        $this->sweep();
        $this->assertCount(7, $this->seen);
    }

    public function test_s_327_5_2_no_retry_is_planned_after_the_6_day_limit(): void
    {
        $this->answers = [0];
        $row = $this->newOrder();
        $this->at(6 * 86400 - 60);
        $this->work();
        $this->assertSame([['waiting', 'no_answer', 1], 6 * 86400], [$this->outcome($row), $this->next($row)], 'exactly 6 days is still allowed');
        $this->at(6 * 86400);
        $this->sweep();

        $this->assertSame(['failed', 'no_answer', 2], $this->outcome($row));
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function retryAfter(): array
    {
        return ['seconds' => ['120', 120], 'one hour' => ['3600', 3600], 'shorter than the schedule' => ['5', 60], 'zero' => ['0', 60], 'over an hour' => ['3601', 60],
            'very long' => [str_repeat('9', 400), 60], 'negative' => ['-5', 60], 'words' => ['soon', 60], 'decimal' => ['120.5', 60],
            'an HTTP date' => ['Fri, 23 Oct 2026 02:25:00 GMT', 300], 'a past date' => ['Fri, 23 Oct 2026 02:00:00 GMT', 60], 'a date over an hour away' => ['Fri, 23 Oct 2026 05:00:00 GMT', 60]];
    }

    #[DataProvider('retryAfter')]
    public function test_s_327_5_2_a_valid_retry_after_of_up_to_an_hour_is_honoured(string $header, int $wait): void
    {
        $this->answers = [[429, '', ['Retry-After' => $header]]];
        $row = $this->newOrder();
        $this->work();

        $this->assertSame($wait, $this->next($row));
    }

    public function test_s_327_5_1_message_sends_still_build_the_same_request(): void
    {
        Cache::flush();
        $q = (new GatewayProvider())->request(self::PAGE, '10 01', '7001', [['type' => 'text', 'text' => 'Hi']], 'ref-1');
        $this->assertSame(['forbeast', 'forbeast', self::BASE . '/v1/pages/10%2001/messages', self::KEY], [$q['gateway'], $q['route'], $q['url'], $q['key']]);

        $this->clear('forbeast', 'token');
        $this->assertNull((new GatewayProvider())->request(self::PAGE, '1001', '7001', [], 'r'));
        config(['services.gateway.key' => 'fbs_global']);
        $this->assertSame('fbs_global', (new GatewayProvider())->request(self::PAGE, '1001', '7001', [], 'r')['key'], 'message sends keep the gateway-wide key');
    }
}
