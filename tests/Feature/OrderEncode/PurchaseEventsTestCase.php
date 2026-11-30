<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\MacroOutput;
use App\Services\OrderEncode\PurchaseEvents;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 327: ang base ng mga test ng Purchase event. Fake na gateway (walang totoong tawag), at ang job ay pinapatakbo ng test.
 *
 * Tatlong bantay sa bawat test (amendment 2 at 3), na nagpapabagsak nito kahit sinalo ng app ang error:
 * - ang eksaktong URL lang na pinayagan ng test ($allowed) ang puwedeng tawagin;
 * - ang order ay naka-save na "sending" bago ang bawat tawag;
 * - walang ikalawang tawag ang order na nakakuha ng sagot na hindi "hawak" (ang kilalang tanggi bago ang Meta, o 404 na walang code).
 */
abstract class PurchaseEventsTestCase extends UploadEncodeTestCase
{
    protected const BASE = 'https://gw.example.test/api';
    protected const KEY = 'fbp_test_page_key';
    protected const POST_URL = 'https://gw.example.test/api/v1/pages/1001/purchase-events';
    protected const SENT = ['status' => 'sent', 'events_received' => 1, 'meta_code' => null, 'meta_subcode' => null, 'meta_message' => null, 'fbtrace_id' => 'AbC'];
    protected const MIGRATION = 'database/migrations/2026_11_30_100000_create_macro_output_purchase_events_table.php';

    /** @var array<int, mixed> ang mga sagot, sunod-sunod; ang huli ay inuulit: [status, body, headers], 0 = walang sagot, o closure */
    protected array $answers = [];
    /** @var array<int, Request> */
    protected array $seen = [];
    /** Ang mga option ng huling tawag (ang timeout at redirect). */
    protected array $options = [];
    /** @var array<int, string> ang eksaktong URL na puwedeng tawagin ng test */
    protected array $allowed = [self::POST_URL];
    /** Puwedeng tumawag sa fake na OpenAI (ang encode); kung hindi, pumapalya ang test. */
    protected bool $openAi = false;
    /** @var array<int, string> ang mga tawag na hindi pinayagan, at ang mga paglabag sa dalawang bantay ng tawag */
    protected array $strays = [];
    /** @var array<string, bool> ang mga order_ref na hindi na puwedeng tawagan */
    private array $closed = [];
    /** Ilang naka-queue na job ang napatakbo na (sunod-sunod, gaya ng queue). */
    private int $ran = 0;
    private int $nextPsid = 8000;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ITEM_NAME', 'COD', 'botcake_ad_id'] as $c) {
            if (!Schema::hasColumn('macro_output', $c)) Schema::table('macro_output', fn (Blueprint $t) => $t->string($c)->nullable());
        }
        Artisan::call('migrate', ['--path' => [self::MIGRATION]]);
        $this->at(0);
        Queue::fake([\App\Jobs\EncodeOrder::class, \App\Jobs\ResumeChatbotAi::class, \App\Jobs\RunSpotAstra::class, \App\Jobs\RunEncodeAstra::class, SendPurchaseEvent::class]);
        config([
            'app.url' => 'https://likha.example.test', 'order_encode.forbeast.site' => null,
            'services.gateway.url' => self::BASE, 'services.gateway.key' => '', 'services.gateway.urls' => '', 'services.incepxionbot.url' => '',
            'purchase_events.since' => '2026-01-01T00:00:00+08:00',
        ]);
        $this->setting('botcake', 'page_id', self::PAGE_ID);
        $this->setting('forbeast', 'token', self::KEY, true);
        $this->turn('on');
        $this->answers = [[200, self::SENT]];
        Cache::flush();
        $this->fakeGateway();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
        $this->assertSame([], $this->strays, 'a call that is not allowed');
    }

    /** A new fake OpenAI swaps the whole HTTP factory: the fake gateway is put back on it. */
    protected function gpt(array $answers = []): void
    {
        $this->openAi = true;
        parent::gpt($answers);
        $this->fakeGateway();
    }

    protected function liveOrder(string $cxd, array $over = [], int $psid = self::PSID, ?string $runId = null, string $page = self::PAGE): \App\Models\OrderEncode
    {
        $this->openAi = true;

        return parent::liveOrder($cxd, $over, $psid, $runId, $page);
    }

    /** Pinapayagan ang purchase-events ng page na ito sa address na ito. */
    protected function allow(string $base, string $pageId = self::PAGE_ID): void
    {
        $this->allowed[] = $base . '/v1/pages/' . $pageId . '/purchase-events';
    }

    private function fakeGateway(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r, array $options) {
            $this->options = $options;
            if ($this->openAi && in_array($r->url(), ['https://api.openai.com/v1/chat/completions', 'https://api.openai.com/v1/responses'], true)) return null;
            if ($r->method() === 'POST' && in_array($r->url(), $this->allowed, true)) return $this->answer($r);
            $this->strays[] = $r->method() . ' ' . $r->url();

            return Http::response([], 500);
        });
    }

    private function answer(Request $r)
    {
        $this->seen[] = $r;
        $ref = (string) $r['order_ref'];
        if (isset($this->closed[$ref])) $this->strays[] = 'a second call for ' . $ref . ' after an answer that does not hold it';
        $state = $this->event((int) preg_replace('/\D+/', '', $ref))?->state;
        if ($state !== 'sending') $this->strays[] = 'called ' . $ref . ' while it is ' . var_export($state, true) . ', not sending';
        $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        $this->closed[$ref] = true; // pati kapag walang sagot o may exception
        if ($a instanceof \Closure) $a = $a($r);
        if ($a === 0) throw new ConnectionException('cURL error 28: timed out for ' . $r->url());
        if (self::holds($a)) unset($this->closed[$ref]);

        return Http::response($a[1] ?? null, $a[0], $a[2] ?? []);
    }

    /** Ang sagot na puwedeng sundan ng isa pang tawag: isinulat dito nang hiwalay sa app, mula sa 071 at sa amendment 3. */
    private static function holds(array $a): bool
    {
        $code = is_array($a[1] ?? null) && is_array($a[1]['error'] ?? null) ? ($a[1]['error']['code'] ?? null) : null;
        $known = [[401, 'unauthorized'], [403, 'page_kept'], [404, 'page_not_found'], [404, 'unknown_host'], [409, 'app_not_connected']];

        return in_array([$a[0], $code], $known, true) || $a[0] === 404;
    }

    protected function setting(string $provider, string $key, string $value, bool $secret = false, string $page = self::PAGE): void
    {
        app(PageSettings::class)->set($page, $provider, $key, $value, $secret, null, true);
    }

    /** Ang setting na inalis (gaya ng "clear" sa page settings). */
    protected function clear(string $provider, string $key, string $page = self::PAGE): void
    {
        app(PageSettings::class)->deactivate(\App\Models\PageSetting::where('page_name', $page)->where('provider', $provider)->where('key', $key)->where('active', true)->sole());
    }

    protected function turn(string $value, string $page = self::PAGE): void
    {
        $this->setting('meta', 'purchase_events', $value, false, $page);
    }

    /** Isang pangalawang page na naka-set up din (sariling page id at key). */
    protected function secondPage(): void
    {
        $this->setting('botcake', 'page_id', '2002', false, 'Page Dos');
        $this->setting('forbeast', 'token', 'fbp_second_key', true, 'Page Dos');
        $this->turn('on', 'Page Dos');
    }

    /** Isang bagong order ng chat (gaya ng gawa ng LiveOrder), saka ang queue ng event. */
    protected function newOrder(array $over = [], mixed $pageId = self::PAGE_ID): MacroOutput
    {
        $row = MacroOutput::create($over + ['TIMESTAMP' => '10:15 23-10-2026', 'ts_date' => '2026-10-23', 'PAGE' => self::PAGE, 'fb_name' => 'Ana FB',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567', 'COD' => '998', 'botcake_psid' => (string) $this->nextPsid++]);
        PurchaseEvents::created($row, $pageId);

        return $row;
    }

    /**
     * Pinapatakbo ang mga naka-queue na job na hindi pa napapatakbo, sunod-sunod, mula sa payload nito (gaya ng worker).
     * $calls: tumitigil pagkatapos ng ganito karaming tawag (ang mabagal na mga worker).
     */
    protected function work(?int $calls = null): int
    {
        $n = 0;
        $stop = $calls === null ? PHP_INT_MAX : count($this->seen) + $calls;
        foreach (array_slice(Queue::pushed(SendPurchaseEvent::class)->values()->all(), $this->ran) as $job) {
            if (count($this->seen) >= $stop) break;
            $this->ran++;
            app()->call([unserialize(serialize($job)), 'handle']);
            $n++;
        }

        return $n;
    }

    /** Ang sweep sa oras na ito, saka ang mga job nito. */
    protected function sweep(): array
    {
        $out = app(PurchaseEvents::class)->sweep();
        $this->work();

        return $out;
    }

    protected function send(MacroOutput|int $row): void
    {
        app(PurchaseEvents::class)->run(is_int($row) ? $row : (int) $row->id);
    }

    protected function event(MacroOutput|int $row): ?object
    {
        return DB::table(PurchaseEvents::TABLE)->where('macro_output_id', is_int($row) ? $row : $row->id)->first();
    }

    /** @return array{0: string, 1: ?string, 2: int} [state, error_code, attempts] */
    protected function outcome(MacroOutput|int $row): array
    {
        $e = $this->event($row);

        return [$e->state, $e->error_code, (int) $e->attempts];
    }

    /** Ilang segundo mula sa simula ng test ang next_at ng order. */
    protected function next(MacroOutput|int $row): int
    {
        return (int) $this->event($row)->next_at - Carbon::parse('2026-10-23 10:20:00', 'Asia/Manila')->getTimestamp();
    }

    /** Ang oras ng test: ilang segundo mula 10:20 ng Manila. */
    protected function at(int $seconds): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:20:00', 'Asia/Manila')->addSeconds($seconds));
    }

    protected function pushed(): int
    {
        return Queue::pushed(SendPurchaseEvent::class)->count();
    }

    /** @return array{0: int, 1: array} isang tanggi ng Meta sa pamamagitan ng gateway */
    protected static function meta(?int $code, ?int $subcode = null): array
    {
        return [502, ['status' => 'failed', 'events_received' => null, 'meta_code' => $code, 'meta_subcode' => $subcode, 'meta_message' => 'SENTINEL-META-TEXT', 'fbtrace_id' => 'x']];
    }
}
