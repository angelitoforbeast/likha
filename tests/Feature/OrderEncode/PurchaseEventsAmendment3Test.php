<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\MacroOutput;
use App\Services\OrderEncode\PurchaseEvents;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 327, amendment 3 (at ang desisyon 2 at 6 ng amendment 2): ang tawag na hindi tiyak kung umabot sa Meta ay pangwakas, at
 * walang daan na gumagawa ng ikalawang tawag. Ang base ay may sariling bantay sa bawat tawag ng bawat test.
 */
class PurchaseEventsAmendment3Test extends PurchaseEventsTestCase
{
    private const OTHER = 'https://other.example.test/api';

    private static function refusal(int $http, ?string $code): array
    {
        return [$http, $code === null ? '<html>' : ['error' => ['code' => $code, 'message' => 'SENTINEL']]];
    }

    /** Ang bawat bagay na puwedeng magpatakbo ulit ng order. @return array<string, array{0: string}> */
    public static function disturbances(): array
    {
        return array_map(fn ($d) => [$d], ['the sweep' => 'sweep', 'a duplicate job' => 'job', 'both switches off then on' => 'switches', 'an address change' => 'address',
            'a page id change and back' => 'page', 'a page pause and its trial' => 'pause', 'an emptied cache' => 'cache']);
    }

    private function disturb(MacroOutput $row, string $what): void
    {
        $this->allow(self::OTHER);
        $this->allow(self::BASE, '9009');
        match ($what) {
            'sweep' => null,
            'job' => app()->call([unserialize(serialize(new SendPurchaseEvent((int) $row->id))), 'handle']),
            'switches' => (function () {
                config(['purchase_events.since' => '']);
                $this->turn('off');
                $this->sweep();
                config(['purchase_events.since' => '2026-01-01T00:00:00+08:00']);
                $this->turn('on');
            })(),
            'address' => config(['services.gateway.url' => self::OTHER]),
            'page' => (function () use ($row) {
                $this->setting('botcake', 'page_id', '9009');
                $this->send($row);
                $this->sweep();
                $this->setting('botcake', 'page_id', self::PAGE_ID);
            })(),
            'pause' => Cache::put(PurchaseEvents::pauseKey(self::PAGE_ID), now()->getTimestamp() + 1800, 604800),
            'cache' => Cache::flush(),
        };
        $start = now()->copy();
        foreach ([0, 60, 599, 600, 1800, 1860, 3600, 7200, 86400, 5 * 86400] as $seconds) {
            \Carbon\Carbon::setTestNow($start->copy()->addSeconds($seconds));
            $this->sweep();
            $this->send($row);
        }
    }

    // ---- Ang talahanayan ----

    /** @return array<string, array{0: mixed, 1: string}> sagot, error_code */
    public static function unclear(): array
    {
        $shape = fn (array $over = []) => [502, $over + self::meta(200)[1]];
        $less = self::meta(200)[1];
        unset($less['fbtrace_id']);
        $out = [
            'no answer' => [0, 'no_answer'],
            'connection refused' => [fn (Request $r) => throw new ConnectionException('cURL error 7', 0, new ConnectException('cURL error 7: refused', $r->toPsrRequest(), null, ['errno' => 7, 'error' => 'refused'])), 'no_answer'],
            'any exception' => [fn () => throw new \RuntimeException('x'), 'no_answer'],
            '409 in_progress' => [self::refusal(409, 'in_progress'), 'in_progress'],
            '409 unknown' => [self::refusal(409, 'other'), 'http_409'],
            '429 as Laravel sends it' => [[429, ['message' => 'Too Many Attempts.'], ['Retry-After' => '30', 'X-RateLimit-Limit' => '6000', 'X-RateLimit-Remaining' => '0']], 'http_429'],
            '429 html' => [[429, '<html>'], 'http_429'],
            '500' => [[500, ''], 'http_500'], '503' => [[503, '<html>'], 'http_503'], '504' => [[504, ''], 'http_504'],
            '503 in the exact shape' => [[503, self::meta(190)[1]], 'http_503'],
            '502 html' => [[502, '<html>'], 'http_502'], '502 no Meta code' => [self::meta(null), 'http_502'],
            '502 code as text' => [$shape(['meta_code' => '200']), 'http_502'],
            '502 setup code, events_received 1' => [$shape(['events_received' => 1]), 'http_502'],
            '502 setup code, one more key' => [$shape(['extra' => 1]), 'http_502'],
            '502 setup code, one key less' => [[502, $less], 'http_502'],
            '502 setup code, status sent' => [$shape(['status' => 'sent']), 'http_502'],
            'redirect' => [[302, '', ['Location' => 'https://evil.example.test/']], 'redirect'],
            '200 without status' => [[200, ['ok' => true]], 'not_confirmed'], '200 invalid JSON' => [[200, '{"status":"sent"'], 'not_confirmed'],
            '202 sent' => [[202, self::SENT], 'not_confirmed'],
            '200 sent but too large' => [[200, '{"status":"sent","x":"' . str_repeat('a', 70000) . '"}'], 'not_confirmed'],
            '400' => [[400, ''], 'http_400'], '408' => [[408, ''], 'http_408'], '418' => [[418, ''], 'http_418'],
            '401 with the code of a 403' => [self::refusal(401, 'page_kept'), 'http_401'],
        ];
        foreach ([1, 2, 4, 17, 32, 613, 80006, 100, 368, 506, 999] as $code) $out['502 Meta ' . $code] = [self::meta($code), 'http_502'];
        unset($out['401 with the code of a 403']); // sariling test: pangwakas na setup

        return $out;
    }

    #[DataProvider('unclear')]
    public function test_s_327_a3_1_an_unclear_call_is_final_and_nothing_calls_it_again(mixed $answer, string $code): void
    {
        $this->answers = [$answer, [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        $e = $this->event($row);
        $this->assertSame(['failed:unconfirmed', $code, 1], $this->outcome($row));
        $this->assertSame([null, now()->getTimestamp()], [$e->next_at, (int) $e->failed_at]);
        $this->assertNull(Cache::get('purchase-events:fails:' . self::PAGE_ID), 'it does not count toward the pause');
        $this->assertNotSame('Other', PurchaseEvents::cause($code));

        foreach (self::disturbances() as [$what]) $this->disturb($row, $what);
        $this->assertSame([['failed:unconfirmed', $code, 1], 1], [$this->outcome($row), count($this->seen)]);
    }

    /** @return array<string, array{0: mixed, 1: string, 2: string}> */
    public static function finals(): array
    {
        return [
            'sent' => [[200, self::SENT], 'sent', ''],
            '422 validation' => [[422, ['message' => 'x', 'errors' => []]], 'failed', 'http_422'],
            '422 page_not_connected' => [self::refusal(422, 'page_not_connected'), 'failed', 'page_not_connected'],
            '404 html' => [[404, '<html>'], 'failed:unconfirmed', 'http_404'],
            '404 too large' => [[404, str_repeat('a', 70000)], 'failed:unconfirmed', 'http_404'],
            '401 with no code' => [self::refusal(401, null), 'failed:setup', 'http_401'],
            '403 with no code' => [self::refusal(403, null), 'failed:setup', 'http_403'],
            '401 with the code of a 403' => [self::refusal(401, 'page_kept'), 'failed:setup', 'http_401'],
            '403 with the code of a 404' => [self::refusal(403, 'page_not_found'), 'failed:setup', 'http_403'],
            'Meta permission' => [self::meta(200, 5), 'failed:setup', 'meta_permission'],
            'Meta permission, events_received 0' => [[502, ['events_received' => 0] + self::meta(10)[1]], 'failed:setup', 'meta_permission'],
            'Meta token' => [self::meta(190), 'failed:setup', 'meta_token'],
        ];
    }

    #[DataProvider('finals')]
    public function test_s_327_a3_1_every_other_final_answer_is_never_called_again(mixed $answer, string $state, string $code): void
    {
        $this->answers = [$answer, [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        foreach (self::disturbances() as [$what]) $this->disturb($row, $what);

        $this->assertSame([[$state, $code === '' ? null : $code, 1], 1], [$this->outcome($row), count($this->seen)]);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function coded(): array
    {
        return ['401' => [401, 'unauthorized'], '403' => [403, 'page_kept'], '404 page' => [404, 'page_not_found'], '404 host' => [404, 'unknown_host'], '409' => [409, 'app_not_connected']];
    }

    #[DataProvider('coded')]
    public function test_s_327_a3_1_only_a_held_refusal_is_called_again_and_an_unclear_answer_then_ends_it(int $http, string $code): void
    {
        $this->answers = [self::refusal($http, $code), self::refusal($http, $code), 0, [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        $this->assertSame(['waiting', $code, 1], $this->outcome($row));
        $this->at(1800);
        $this->sweep();
        $this->assertSame(['waiting', $code, 2], $this->outcome($row), 'attempts counts every call and never goes down');
        $this->at(3600);
        $this->sweep();
        $this->assertSame(['failed:unconfirmed', 'no_answer', 3], $this->outcome($row));
        foreach (self::disturbances() as [$what]) $this->disturb($row, $what);
        $this->assertCount(3, $this->seen);
    }

    // ---- Amendment 2, desisyon 2: ang address ----

    /** @return array<string, array{0: array<int, ?string>, 1: bool}> ang mga 404 (code, o null), puwede bang sumunod sa bagong address */
    public static function refusalOrders(): array
    {
        return [
            'coded' => [['unknown_host'], true], 'coded, coded' => [['unknown_host', 'page_not_found'], true],
            'uncoded' => [[null], false], 'uncoded then coded' => [[null, 'unknown_host'], false], 'coded then uncoded' => [['unknown_host', null], false],
            'coded, uncoded, coded' => [['unknown_host', null, 'unknown_host'], false],
        ];
    }

    #[DataProvider('refusalOrders')]
    public function test_s_327_a2_2_only_a_coded_refusal_frees_the_address_and_never_after_an_uncoded_one(array $codes, bool $free): void
    {
        $this->answers = [...array_map(fn ($c) => $c === null ? self::notLive() : self::refusal(404, $c), $codes), [200, self::SENT]];
        $row = $this->newOrder();
        $this->work();
        for ($i = 1; $i < count($codes); $i++) {
            $this->at(1800 * $i);
            $this->sweep();
        }
        $this->assertSame(['waiting', $codes[count($codes) - 1] ?? 'no_route', count($codes)], $this->outcome($row));
        $this->allow(self::OTHER);
        config(['services.gateway.url' => self::OTHER]);
        $this->at(1800 * count($codes));
        $this->sweep();

        $this->assertSame($free ? ['sent', null, count($codes) + 1] : ['failed', 'target_changed', count($codes)], $this->outcome($row));
        $this->assertCount(count($codes) + ($free ? 1 : 0), $this->seen);
    }

    public function test_s_327_a2_2_only_the_missing_route_404_goes_out_again_at_the_same_address_up_to_6_days(): void
    {
        $this->answers = [self::notLive(), self::notLive(), [200, self::SENT]];
        [$a, $b] = [$this->newOrder(), $this->newOrder()];
        $this->send($a);
        $this->at(1800);
        app(PurchaseEvents::class)->sweep();
        $this->send($a);
        $this->assertSame(['waiting', 'no_route', 2], $this->outcome($a));
        $this->at(6 * 86400);
        app(PurchaseEvents::class)->sweep();
        $this->send($a);
        $this->assertSame(['sent', null, 3], $this->outcome($a));
        $this->assertCount(1, array_unique(array_map(fn (Request $r) => $r->url() . $r->body(), $this->seen)));

        $this->at(6 * 86400 + 1);
        $this->sweep();
        $this->assertSame(['failed', 'too_old', 0], $this->outcome($b));
    }

    public function test_s_327_a2_2_an_uncoded_401_or_403_is_final_and_still_counts_toward_the_pause_and_alert(): void
    {
        $this->answers = [self::refusal(401, null), self::refusal(403, null), self::refusal(403, null)];
        for ($i = 0; $i < 4; $i++) {
            $this->unhold();
            $this->send($last = $this->newOrder());
        }

        $this->assertSame([3, 'paused'], [DB::table(PurchaseEvents::TABLE)->where('state', 'failed:setup')->count(), $this->event($last)->state]);
        \App\Models\BotcakeChat::forgetPageMap();
        $this->assertCount(1, PurchaseEvents::alerts());
    }

    // ---- Mga job na napatay ----

    /** Ang row sa isang sandali ng takbo, at kung ilang tawag ang nagawa noon. @return array{0: MacroOutput, 1: int} */
    private function killed(string $point): array
    {
        $row = $this->newOrder();
        $inside = null;
        $this->answers = [function () use ($row, &$inside) {
            $inside = (array) $this->event($row);

            return [200, self::SENT];
        }, [200, self::SENT]];
        if ($point === 'after the answer, the write fails') {
            DB::statement("CREATE TRIGGER fail_result BEFORE UPDATE ON " . PurchaseEvents::TABLE . " WHEN NEW.state = 'sent' BEGIN SELECT RAISE(ABORT, 'write lost'); END");
            $this->send($row);
            DB::statement('DROP TRIGGER fail_result');
            $this->assertSame('sending', $this->event($row)->state);

            return [$row, 1];
        }
        if ($point === 'after sending is saved, before the call') {
            DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->update(['state' => 'sending', 'attempts' => 1, 'next_at' => now()->getTimestamp() + 600]);

            return [$row, 0];
        }
        $this->send($row); // habang tumatawag, o tinanggap na ng Meta at wala pang sagot: ang row ay gaya ng nasa loob ng tawag
        DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->update($inside);

        return [$row, 1];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function kills(): array
    {
        $out = [];
        foreach (['after sending is saved, before the call', 'during the call', 'after Meta accepts, before the answer', 'after the answer, the write fails'] as $point) {
            foreach (self::disturbances() as $name => [$what]) $out[$point . ' + ' . $name] = [$point, $what];
        }

        return $out;
    }

    #[DataProvider('kills')]
    public function test_s_327_a3_2_after_sending_is_saved_a_killed_job_is_never_followed_by_another_call(string $point, string $what): void
    {
        [$row, $calls] = $this->killed($point);
        $this->assertSame([$calls, 'sending'], [count($this->seen), $this->event($row)->state]);
        $this->disturb($row, $what);

        $this->assertSame([['failed:unconfirmed', 'no_result', 1], $calls], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_a3_2_a_job_killed_before_sending_is_saved_made_no_call_and_is_sent_once_later(): void
    {
        DB::statement("CREATE TRIGGER fail_claim BEFORE UPDATE ON " . PurchaseEvents::TABLE . " WHEN NEW.state = 'sending' BEGIN SELECT RAISE(ABORT, 'write lost'); END");
        $row = $this->newOrder();
        $this->work();
        $this->assertSame([['queued', null, 0], 0], [$this->outcome($row), count($this->seen)], 'the write failed, so there was no call');
        DB::statement('DROP TRIGGER fail_claim');
        $this->at(1800);
        $this->sweep();

        $this->assertSame([['sent', null, 1], 1], [$this->outcome($row), count($this->seen)]);
    }

    /** @return array<string, array{0: string, 1: array, 2: int}> ang abala, ang resulta, ilang tawag */
    public static function early(): array
    {
        $sent = ['sent', null, 1];

        return ['the sweep' => ['sweep', $sent, 1], 'a duplicate job' => ['job', $sent, 1], 'both switches off then on' => ['switches', ['skipped:off', null, 0], 0],
            'an address change' => ['address', $sent, 1], 'a page id change and back' => ['page', ['failed', 'target_changed', 0], 0],
            'a page pause and its trial' => ['pause', $sent, 1], 'an emptied cache' => ['cache', $sent, 1]];
    }

    #[DataProvider('early')]
    public function test_s_327_a4_t_a_process_stopped_before_sending_is_saved_makes_at_most_one_call_after_any_disturbance(string $what, array $outcome, int $calls): void
    {
        DB::statement("CREATE TRIGGER fail_claim BEFORE UPDATE ON " . PurchaseEvents::TABLE . " WHEN NEW.state = 'sending' BEGIN SELECT RAISE(ABORT, 'write lost'); END");
        $row = $this->newOrder();
        $this->work();
        DB::statement('DROP TRIGGER fail_claim');
        $this->assertSame([['queued', null, 0], 0], [$this->outcome($row), count($this->seen)]);
        $this->disturb($row, $what);

        $this->assertSame([$outcome, $calls], [$this->outcome($row), count($this->seen)]);
    }

    public function test_s_327_a3_2_there_is_no_call_inside_an_open_transaction_which_could_lose_sending(): void
    {
        $row = $this->newOrder();
        DB::beginTransaction();
        $this->send($row);
        DB::rollBack();
        $this->assertSame([['queued', null, 0], 0], [$this->outcome($row), count($this->seen)]);
        $this->send($row);
        $this->assertSame('sent', $this->event($row)->state);
    }

    public function test_s_327_a3_2_a_stale_sending_order_is_unconfirmed_even_while_the_site_is_off(): void
    {
        [$row] = $this->killed('during the call');
        config(['purchase_events.since' => '']);
        $this->at(599);
        $this->sweep();
        $this->assertSame('sending', $this->event($row)->state);
        $this->at(600);
        $this->sweep();
        $this->assertSame(['failed:unconfirmed', 'no_result', 1], $this->outcome($row));
    }

    // ---- Ang huling dumating na sagot ----

    /** @return array<string, array{0: mixed, 1: array}> */
    public static function late(): array
    {
        return [
            'sent' => [[200, self::SENT], ['sent', null, 1]], 'a coded refusal' => [self::refusal(404, 'unknown_host'), ['failed:unconfirmed', 'no_result', 1]],
            'an uncoded 404' => [self::refusal(404, null), ['failed:unconfirmed', 'no_result', 1]], 'a Meta setup code' => [self::meta(200), ['failed:unconfirmed', 'no_result', 1]],
            'a 422' => [[422, ''], ['failed:unconfirmed', 'no_result', 1]], 'no answer' => [0, ['failed:unconfirmed', 'no_result', 1]],
        ];
    }

    #[DataProvider('late')]
    public function test_s_327_a3_3_only_a_late_proven_sent_of_the_same_attempt_changes_an_unconfirmed_order(mixed $answer, array $outcome): void
    {
        $row = $this->newOrder();
        $this->answers = [function () use ($row, $answer) {
            $this->at(600);
            app(PurchaseEvents::class)->sweep();
            $this->assertSame('failed:unconfirmed', $this->event($row)->state);

            return $answer;
        }];
        $this->send($row);

        $this->assertSame($outcome, $this->outcome($row));
        $this->assertSame($outcome[0] === 'sent', $this->event($row)->failed_at === null);
        $this->assertNull(Cache::get('purchase-events:fails:' . self::PAGE_ID), 'a late refusal does not count toward the pause');
        foreach (self::disturbances() as [$what]) $this->disturb($row, $what);
        $this->assertCount(1, $this->seen);
    }

    public function test_s_327_a3_3_a_late_sent_of_another_attempt_is_refused(): void
    {
        foreach (['sending', 'failed:unconfirmed'] as $state) {
            $row = $this->newOrder();
            $this->answers = [function () use ($row, $state) {
                DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $row->id)->update(['state' => $state, 'attempts' => 2]);

                return [200, self::SENT];
            }];
            $this->send($row);
            $this->assertSame([$state, 2], [$this->event($row)->state, (int) $this->event($row)->attempts]);
        }
    }

    // ---- Ang pause at ang panel ----

    public function test_s_327_a3_4_unconfirmed_orders_do_not_pause_or_alert_and_a_trial_can_be_one(): void
    {
        $this->answers = [0];
        for ($i = 0; $i < 6; $i++) {
            $this->unhold();
            $this->send($this->newOrder());
        }
        $this->unhold();
        \App\Models\BotcakeChat::forgetPageMap();
        $this->assertSame([6, null, []], [count($this->seen), Cache::get(PurchaseEvents::pauseKey(self::PAGE_ID)), PurchaseEvents::alerts()]);

        $this->answers = [self::notLive()];
        for ($i = 0; $i < 4; $i++) $this->send($row = $this->newOrder());
        $this->assertSame('paused', $this->event($row)->state);
        $this->seen = [];
        $this->answers = [0];
        DB::table(PurchaseEvents::TABLE)->where('state', 'waiting')->update(['next_at' => now()->getTimestamp() + 86400]);
        $this->at(1800);
        $this->sweep();
        $this->assertSame([['failed:unconfirmed', 'no_answer', 1], 1], [$this->outcome($row), count($this->seen)]);
        $this->send($next = $this->newOrder());
        for ($m = 31; $m < 60; $m++) {
            $this->at($m * 60);
            $this->sweep();
        }
        $this->assertSame(['paused', 1], [$this->event($next)->state, count($this->seen)], 'still one trial per 30 minutes');
    }

    public function test_s_327_a3_4_the_panel_shows_the_number_and_the_last_time_with_no_button(): void
    {
        $this->answers = [0];
        $this->send($this->newOrder());
        $this->at(3600);
        $this->send($this->newOrder());
        $r = $this->actingAs($this->user())->get('/order-encode/purchase-events')->assertOk();

        $this->assertSame(['today' => 2, 'week' => 2, 'last' => '2026-10-23 11:20'], $r->viewData('panel')['unconfirmed']);
        $r->assertSee('May or may not have been counted. Not sent again.')->assertSee('2026-10-23 11:20');
        $this->assertDoesNotMatchRegularExpression('/<(form|button|input|select)\b/', (string) file_get_contents(resource_path('views/order-encode/purchase-events.blade.php')));
    }

    // ---- Walang nakatagong ulit (patakaran 6) at ang 64 KB (amendment 2, desisyon 6) ----

    private function finishWithoutResponse(array $options, int $errno): int
    {
        $calls = 0;
        $handler = function () use (&$calls) {
            $calls++;

            return new FulfilledPromise(new PsrResponse(200));
        };
        $easy = new EasyHandle();
        $easy->handle = curl_init();
        $easy->errno = $errno;
        $easy->request = new PsrRequest('POST', 'https://gw.example.test/x', [], 'body');
        $easy->options = $options;
        $promise = CurlFactory::finish($handler, $easy, new CurlFactory(1));
        $promise->then(null, fn () => null);

        return $calls;
    }

    public function test_s_327_a3_6_guzzle_and_curl_never_send_the_post_again(): void
    {
        $this->newOrder();
        $this->work();
        $o = $this->options;

        // Ang Guzzle ay umuulit nang kusa kapag walang error at walang sagot, o error 65; ang option ng app ang pumipigil.
        foreach ([0, 65] as $errno) {
            $this->assertSame(1, $this->finishWithoutResponse([], $errno), 'without the option Guzzle sends it again');
            $this->assertSame(0, $this->finishWithoutResponse(['_curl_retries' => $o['_curl_retries'] ?? null], $errno));
        }
        $this->assertSame([true, true], [$o['curl'][CURLOPT_FRESH_CONNECT] ?? null, $o['curl'][CURLOPT_FORBID_REUSE] ?? null]);
        $this->assertSame([false, false, 5, 60], [$o['allow_redirects'], $o['expect'] ?? null, $o['connect_timeout'], $o['timeout']]);
        $this->assertSame('1.1', $this->seen[0]->toPsrRequest()->getProtocolVersion()); // ang tahasang setting: test_s_327_a4_t_the_calls_are_pinned…
        $this->assertFalse(isset($o['stream']) && $o['stream']);
    }

    public function test_s_327_a3_6_the_app_has_no_other_retry_or_release(): void
    {
        $service = (string) file_get_contents(app_path('Services/OrderEncode/PurchaseEvents.php'));
        $job = (string) file_get_contents(app_path('Jobs/SendPurchaseEvent.php'));
        $this->assertDoesNotMatchRegularExpression('/->(retry|release|pool)\((?!\))|Http::retry|retryUntil|backoff/', $service . $job);
        $this->assertSame([1, 1], [substr_count($service, 'Http::'), substr_count($service, '->post($url, $body)')]);
        $this->assertSame(1, substr_count($service, "\$url = GatewayProvider::pageEndpoint(\$to['url'], \$pageId, 'purchase-events');"));
        $this->assertStringNotContainsString('graph.facebook', $service);
    }

    public function test_s_327_a2_6_reading_stops_at_64_kb(): void
    {
        // Gaya ng cURL: ang bawat piraso ay sa write function ng app; ang sagot na mas maikli ay nagpapahinto ng download.
        $read = 0;
        $answers = [
            function () use (&$read) {
                $write = $this->options['curl'][CURLOPT_WRITEFUNCTION];
                for ($i = 0; $i < 1000; $i++) {
                    $piece = str_repeat('a', 1024);
                    if ($write(null, $piece) !== 1024) throw new ConnectionException('cURL error 23: Failure writing output to destination');
                    $read += 1024;
                }

                return [200, ''];
            },
        ];
        $this->answers = $answers;
        $row = $this->newOrder();
        $this->work();
        $this->assertSame([65536, ['failed:unconfirmed', 'too_large', 1]], [$read, $this->outcome($row)]);
        $this->unhold();

        // Ang tunay na daan: ang katawan ay nasa write function, at blangko ang katawan ng response.
        $this->answers = [function () {
            $write = $this->options['curl'][CURLOPT_WRITEFUNCTION];
            foreach (str_split((string) json_encode(self::SENT), 7) as $piece) $this->assertSame(strlen($piece), $write(null, $piece));

            return [200, ''];
        }];
        $ok = $this->newOrder();
        $this->work();
        $this->assertSame('sent', $this->event($ok)->state);
        $next = $this->newOrder(); // ang katawan ng naunang tawag ay hindi napupunta sa susunod
        $this->answers = [[200, '']];
        $this->work();
        $this->assertSame(['failed:unconfirmed', 'not_confirmed', 1], $this->outcome($next));
    }
}
