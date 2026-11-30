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
 * Spec 327: ang base ng mga test ng Purchase event. Fake na gateway (walang totoong tawag: ang hindi inaasahang tawag ay
 * nagpapabagsak ng test), at ang job ay pinapatakbo ng test.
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
    /** @var array<int, string> ang mga tawag na hindi sa purchase-events */
    protected array $strays = [];
    /** @var array<int, int> */
    private array $ran = [];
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
        $this->assertSame([], $this->strays, 'an unexpected HTTP call was made');
    }

    /** A new fake OpenAI swaps the whole HTTP factory: the fake gateway is put back on it. */
    protected function gpt(array $answers = []): void
    {
        parent::gpt($answers);
        $this->fakeGateway();
    }

    private function fakeGateway(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $r, array $options) {
            $this->options = $options;
            if (str_starts_with($r->url(), 'https://api.openai.com/')) return null;
            if (str_ends_with($r->url(), '/purchase-events')) return $this->answer($r);
            $this->strays[] = $r->method() . ' ' . $r->url();

            return Http::response([], 500);
        });
    }

    private function answer(Request $r)
    {
        $this->seen[] = $r;
        $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        if ($a instanceof \Closure) $a = $a($r);
        if ($a === 0) throw new ConnectionException('cURL error 28: timed out for ' . $r->url());

        return Http::response($a[1] ?? null, $a[0], $a[2] ?? []);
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

    /** Pinapatakbo ang mga naka-queue na job na hindi pa napapatakbo, mula sa payload nito (gaya ng worker). */
    protected function work(): int
    {
        $n = 0;
        foreach (Queue::pushed(SendPurchaseEvent::class) as $job) {
            if (in_array(spl_object_id($job), $this->ran, true)) continue;
            $this->ran[] = spl_object_id($job);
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
